"""Publish authorized Wiki summaries on one fixed Jira Cloud site."""
import hashlib
import http.client
import json
import os
import re
import subprocess
import sys
import tempfile
import time
from collections import Counter
from pathlib import Path

from jira_attachment_media import (DestinationChanged, Unconfirmed, actor_digest, attachment_inventory, authenticated_identity,
                                   issue_origin, public_get, require, run_bytes)
from jira_review_media import (HERE, UncertainWrite, attachment_proof, attach_media, confirmed_file,
                               durable_intent, durable_record, locked_ledger, pending_uploads)
from jira_review_selection import (StaleReview, baseline_revision, default_branch, references_pull_request,
                                   revalidate, selection, source_review)

FINDINGS = ("Findings from the code review", "Nálezy z kontroly kódu")
CRITERIA = ("Acceptance criteria", "Akceptační kritéria")
MARKERS = ("Technical marker for AI agents", "Technická značka pro AI agenty")
CRITERIA_QUESTIONS = ("Questions about acceptance criteria", "Otázky k akceptačním kritériím")


def expand_title(node):
    return node.get("attrs", {}).get("title", "") if node["type"] == "expand" else ""


def text(node):
    return "".join(child.get("text", "") for child in node.get("content", []))


def title_without_status(node):
    return expand_title(node).removeprefix("✅ ").removeprefix("⚠️ ").removeprefix("❌ ")


def present_review_summary(document, *, keep_opening=False):
    args = [str(Path.home() / ".local/bin/ai-review-engine"), "jira-summary"]
    if keep_opening:
        args.append("--keep-opening")
    return json.loads(run_bytes(*args, data=json.dumps(document).encode()))



def private_bytes(path, limit, mode="private"):
    try:
        return run_bytes(str(Path.home() / ".local/bin/ai-agent-policy"), "tracker-input",
                         mode, str(limit), str(path))
    except subprocess.CalledProcessError:
        raise ValueError("unconfirmed Jira input") from None


def read_pinned(path, digest, private=False, *, limit=65536):
    require(re.fullmatch(r"[0-9a-f]{64}", digest), "invalid pinned input")
    data = private_bytes(path, limit, "private" if private else "wiki")
    require(hashlib.sha256(data).hexdigest() == digest, "pinned content changed")
    return data


def same_json(left, right):
    return json.dumps(left, sort_keys=True, allow_nan=False) == json.dumps(right, sort_keys=True, allow_nan=False)


def fetch(site, path, header, *, limit=131072):
    status, redirect, body = public_get(site, path, header, limit)
    require(status == 200 and not redirect, "Jira did not return the expected resource")
    return json.loads(body)


def comment_mismatch(comment, number, actor, document, *, service_desk):
    if str(comment["id"]) != number or comment["author"]["accountId"] != actor:
        return "readback-identity"
    if comment.get("parentId") is not None:
        return "readback-parent"
    if comment.get("jsdPublic", not service_desk) is not True or comment.get("visibility") is not None:
        return "readback-visibility"
    return None if document is None or same_stored_body(comment["body"], document) else "readback-body"


def same_stored_body(stored, sent, *, include_media=True):
    # Jira adds the display name and the access level to a stored mention, so a mention compares by its account ID only.
    normalize = "bare_mentions" if include_media else "summary_content"
    return run_bytes("jq", "-L", str(HERE), f'include "summary-content"; (.stored | {normalize}) == (.sent | {normalize})',
                     data=json.dumps({"stored": stored, "sent": sent}).encode()).strip() == b"true"


def check_comment(comment, number, actor, body, *, service_desk, updated=None):
    mismatch = comment_mismatch(comment, number, actor, body, service_desk=service_desk)
    if mismatch:
        raise CommentReadbackError(f"previous-comment {mismatch}")
    if updated is not None and comment.get("updated") != updated:
        raise CommentReadbackError("previous-comment readback-body")


def readback_comment(site, path, header, number, actor, document, *, service_desk):
    """Retry only a bounded GET of the known comment. Reasons contain no response data."""
    reason = "readback-transport"
    for delay in (0, 1, 2):
        if delay:
            time.sleep(delay)
        try:
            code, redirect, data = public_get(site, path, header, 131072)
            reason = "readback-http-" + str(code)
            if code == 200 and not redirect:
                reason = comment_mismatch(json.loads(data), number, actor, document, service_desk=service_desk)
                if reason is None:
                    return
        except (OSError, http.client.HTTPException):
            reason = "readback-transport"
        except (Unconfirmed, ValueError, TypeError, KeyError):
            reason = "readback-response"
    raise CommentReadbackError(reason)


class CommentReadbackError(UncertainWrite):
    """Bounded known-ID readback did not verify the publication."""


class CommentResponseError(UncertainWrite):
    def __init__(self, status):
        self.status = status


def send_comment(site, path, header, document, method, status):
    # http.client does not follow redirects or retry mutation requests.
    connection = http.client.HTTPSConnection(site, timeout=30)
    try:
        connection.request(method, path, body=json.dumps({"body": document}).encode(), headers={
            "Authorization": header, "Content-Type": "application/json", "Accept": "application/json"})
        response = connection.getresponse()
        payload = response.read(131073)
        if response.status != status or len(payload) > 131072:
            raise CommentResponseError(response.status)
        try:
            return json.loads(payload)
        except ValueError:
            raise CommentResponseError(response.status) from None
    finally:
        connection.close()


def put_comment(site, path, header, document):
    return send_comment(site, path, header, document, "PUT", 200)


ISSUE = r"https://([a-z0-9-]+\.atlassian\.net)/browse/([A-Z][A-Z0-9_]+-[1-9][0-9]*)"
ID = r"[1-9][0-9]*"
DIGEST = r"[0-9a-f]{64}"
UPDATED = r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:?\d{2})"
FAILED_READ = (Unconfirmed, OSError, KeyError, ValueError, TypeError, subprocess.SubprocessError, http.client.HTTPException)


def context_file(ledger):
    return ledger.with_suffix(".jira-publication.json")


def publication_context(path):
    require(not run_bytes("git", "ls-files", "--", str(path)).strip(), "publication context is tracked")
    return json.loads(private_bytes(path, 16384))


def issue_comment_path(site, key, issue_id, header):
    issue_path = "/rest/api/3/issue/" + issue_id
    issue = fetch(site, issue_path + "?fields=project", header)
    issue_origin(issue, site, key, issue_id)
    project_type = issue["fields"]["project"]["projectTypeKey"]
    require(project_type in ("software", "business", "service_desk"), "unknown Jira visibility contract")
    return issue_path + "/comment", project_type == "service_desk"


def snapshot_edit(issue_url, issue_id, actor, comment_id):
    destination = re.fullmatch(ISSUE, issue_url)
    require(destination and re.fullmatch(ID, issue_id) and re.fullmatch(ID, comment_id)
            and re.fullmatch(r"[A-Za-z0-9:_-]+", actor), "invalid edit target")
    site, key = destination.groups()
    session = authenticated_identity(site, actor)
    require(session[:2] == (site, actor), "unexpected Jira session")
    header = session[2]
    path, service_desk = issue_comment_path(site, key, issue_id, header)
    comment = fetch(site, path + "/" + comment_id, header)
    check_comment(comment, comment_id, actor, None, service_desk=service_desk)
    require(expected_summary(comment["body"]), "the stored body is not a review summary")
    stored_marker(comment["body"], actor_digest())
    updated = comment.get("updated", "")
    require(re.fullmatch(UPDATED, updated), "invalid edit timestamp")
    print(json.dumps({"issue": issue_url, "issue_id": issue_id, "actor": actor, "comment_id": comment_id,
                      "previous_updated": updated}, separators=(",", ":")))


REVIEW_BINDING = {"review_pr", "review_home", "review_id", "review_body_sha256"}
MEDIA_BINDING = REVIEW_BINDING | {"qa_sha256"}


def operation_target(plan):
    """The ledger name of the one operation a publication context binds."""
    site, key = re.fullmatch(ISSUE, plan["issue"]).groups()
    if plan["mode"] == "operator-edit":
        operation = f'edit/{plan["comment_id"]}/{plan.get("previous_sha256", plan.get("previous_updated"))}'
    else:
        operation = f'create/{plan["review_home"]}/{plan["review_id"]}'
    return f'jira summary publication {site}/{key}/{plan["issue_id"]}/{operation}'


def operation_verified(ledger, target):
    """True when the run ledger holds the verified end of that operation: it is finished, never in flight."""
    ledger.seek(0)
    return any(line.rstrip("\n").split("|")[2:] == ["external-write", target, "publication verified (exit 0)"] for line in ledger)


def prepare_report(snapshot_path, wiki_path, review_path, *, edit):
    snapshot = publication_context(Path(snapshot_path).absolute())
    review = publication_context(Path(review_path).absolute())
    expected_snapshot = {"issue", "issue_id", "actor"} | ({"comment_id", "previous_updated"} if edit else set())
    require(set(snapshot) == expected_snapshot, "invalid report snapshot")
    required = {"repository", "pull_requests", "revision", "criteria", "review_author"}
    binding = set(review) - {"documentation_links", "product_owner", "questions_sha256", "report_mode", "tester"}
    if edit:
        expected = required | REVIEW_BINDING if "report_mode" in review else required
        require(binding in (expected, required | MEDIA_BINDING) and review.get("report_mode", "update") == "update",
                "invalid edit review binding")
    else:
        require(binding in (required | REVIEW_BINDING, required | MEDIA_BINDING) and review.get("report_mode") == "new",
                "invalid create review binding")
    if "questions_sha256" in review:
        require(isinstance(review["questions_sha256"], str) and re.fullmatch(r"[0-9a-f]{64}", review["questions_sha256"]),
                "invalid approved questions digest")
    destination = re.fullmatch(ISSUE, snapshot["issue"])
    require(destination and (not edit or re.fullmatch(UPDATED, snapshot["previous_updated"])), "invalid report snapshot")
    wiki = private_bytes(Path(wiki_path).absolute(), 65536, "wiki")
    plan = {"mode": "operator-edit" if edit else "create", **snapshot, **review, "wiki_sha256": hashlib.sha256(wiki).hexdigest()}
    site, key = destination.groups()
    slug = Path(os.environ["AUDIT_TRAIL_FILE"]).stem
    with locked_ledger(slug, writable=True) as (file, ledger):
        publication_guard(ledger, site, key)
        context = context_file(file)
        require(not run_bytes("git", "ls-files", "--", str(context)).strip(), "publication context is tracked")
        if context.exists() or context.is_symlink():
            existing = publication_context(context)
            if not same_json(existing, plan):
                target = operation_target(existing)
                # A verified operation is finished, so the next one replaces its context. An operation that is not
                # verified may still be in flight and keeps it.
                require(operation_verified(ledger, target),
                        f"{context.name} names another operation that the ledger does not show as verified: {target}")
                context.unlink()
        if not (context.exists() or context.is_symlink()):
            with tempfile.NamedTemporaryFile(dir=context.parent, delete=False) as prepared:
                try:
                    prepared.write(json.dumps(plan, separators=(",", ":")).encode())
                    prepared.flush()
                    os.fsync(prepared.fileno())
                    os.link(prepared.name, context, follow_symlinks=False)
                finally:
                    os.unlink(prepared.name)
        print(str(context))


def publication_guard(ledger, site, key, target=None, issue_id=None):
    prefix = f"jira summary publication {site}/"
    reserving = set()
    completed = set()
    require(not pending_uploads(ledger, site, key), "prior attachment pending", UncertainWrite)
    ledger.seek(0)
    for line in ledger:
        _, _, event, name, detail = line.rstrip("\n").split("|")
        if name.startswith(f"jira media summary {site}/{key} ") and event == "note":
            raise UncertainWrite("prior legacy comment pending")
        if name.startswith(prefix):
            previous_key, previous_id, _ = name[len(prefix):].split("/", 2)
            if previous_key != key and previous_id != issue_id:
                continue
            if event == "note" and "publication reserved; " in detail:
                reserving.add(name)
            if event == "external-write" and detail == "publication verified (exit 0)":
                completed.add(name)
    require(not (reserving - completed) and target not in completed, "prior publication pending or already verified", UncertainWrite)


def guard_legacy(site, key):
    slug = Path(os.environ["AUDIT_TRAIL_FILE"]).stem
    with locked_ledger(slug) as (file, ledger):
        publication_guard(ledger, site, key)
        context = context_file(file)
        if context.exists() or context.is_symlink():
            # An in-flight API dispatch cannot be redirected into the text-only ACLI path.
            plan = publication_context(context)
            require(plan["issue"] != f"https://{site}/browse/{key}", "Jira publication context requires API")


def valid_adf(body):
    return isinstance(body, dict) and body.get("type") == "doc" and type(body.get("version")) is int and body["version"] == 1 and isinstance(body.get("content"), list)


def check_wiki(wiki, plan, work):
    source = work / "summary.wiki"
    source.write_bytes(wiki)
    checks = HERE.parent.parent / "pr-summary" / "scripts"
    args = ["php", str(checks / "check-jira-comment.php"), "--criteria", plan["criteria"],
            "--author", plan["review_author"], "--repository", plan["repository"],
            "--jira-issue", plan["issue"], "--revision", plan["revision"],
            "--product-owner", plan.get("product_owner", "none")]
    args.extend(("--tester", plan.get("tester", "none")))
    if "previous_updated" in plan or "report_mode" in plan:
        args.insert(2, "--repeat-review")
    for number in plan["pull_requests"]:
        args.extend(("--pull-request", number))
    for url in plan.get("documentation_links", []):
        args.extend(("--documentation-link", url))
    run_bytes(*args, str(source))


def marked_wiki(wiki, marker):
    """Write the marker italic line in place of the slot of the last block, the only slot the check accepts."""
    lines = wiki.split(b"\n")
    slots = [index for index, line in enumerate(lines) if line.rstrip(b"\r") == b"{agent-marker}"]
    require(slots, "the summary has no marker slot")
    lines[slots[-1]] = ("_" + marker + "_").encode()
    return b"\n".join(lines)


def stored_marker(previous, digest):
    """The marker text of a stored summary; an edit keeps it as it is."""
    blocks = [node for node in previous.get("content", []) if expand_title(node) in MARKERS]
    try:
        marker = blocks[0]["content"][0]["content"][0]["text"] if len(blocks) == 1 else ""
    except (KeyError, IndexError, TypeError):
        marker = ""
    require(re.fullmatch("cr-comment:actor=" + digest + r"( lines=[0-9a-f]{8}(,[0-9a-f]{8})*)?( head=(?:[0-9a-f]{40}|[0-9a-f]{64}))?", marker),
            "the stored summary carries no marker of this account")
    return marker


def wiki_document(wiki):
    document = json.loads(run_bytes(str(Path.home() / ".local/bin/ai-team"), "wiki-to-adf", data=wiki))
    require(valid_adf(document), "invalid converted summary")
    for node in document["content"]:
        if node["type"] == "heading":
            title = "".join(child.get("text", "") for child in node["content"])
            if title.startswith("PR #"):
                require(node["attrs"]["level"] == 3 and len(title) <= 255 and all(
                    text["type"] == "text" and not text.get("marks") for text in node["content"]), "invalid PR heading")
    return document


def expected_summary(body):
    if not valid_adf(body) or not body["content"]:
        return False
    titles = [title_without_status(node) for node in body["content"] if node["type"] == "expand"]
    return any(title in FINDINGS for title in titles) and sum(title in MARKERS for title in titles) == 1 and titles[-1] in MARKERS


def comment_snapshot(site, path, header):
    comments = []
    seen = set()
    total = None
    while True:
        offset = len(comments)
        page = fetch(site, f"{path}?startAt={offset}&maxResults=100&orderBy=created", header, limit=2097152)
        batch = page["comments"]
        count = page["total"]
        require(type(page["startAt"]) is int and page["startAt"] == offset and type(count) is int
                and offset <= count <= 2000 and (total is None or total == count)
                and isinstance(batch, list) and len(batch) <= 100 and offset + len(batch) <= count
                and (batch or offset == count), "incomplete Jira comment snapshot")
        total = count
        for comment in batch:
            number = str(comment["id"])
            require(re.fullmatch(ID, number) and number not in seen and valid_adf(comment["body"])
                    and re.fullmatch(r"[A-Za-z0-9:_-]+", comment["author"]["accountId"]), "invalid comment snapshot")
            seen.add(number)
        comments.extend(batch)
        if len(comments) == total:
            return comments, seen


def issue_has_pull_request(site, key, issue_id, header, pr):
    issue_path = "/rest/api/3/issue/" + issue_id
    issue = fetch(site, issue_path + "?fields=description", header)
    issue_origin(issue, site, key, issue_id)
    if references_pull_request(issue["fields"].get("description"), pr):
        return True

    comments, _ = comment_snapshot(site, issue_path + "/comment", header)
    # A previous review summary cannot establish its own link to the ticket.
    return any(comment.get("visibility") is None and comment.get("jsdPublic", True) is True
               and not expected_summary(comment["body"]) and references_pull_request(comment["body"], pr)
               for comment in comments)


def reject_duplicate(comments, document):
    run_bytes("jq", "-e", "-L", str(HERE), 'include "summary-content"; (.documents | map(summary_content)) as $sources '
              '| all(.comments[]; (.body | summary_content) as $body | $sources | index($body) == null)',
              data=json.dumps({"comments": comments, "documents": [document, present_review_summary(document)]}).encode())


def require_stored_media_preserved(previous):
    """An edit that attaches no approved capture would drop the media the stored comment shows, so it is refused."""
    require(run_bytes("jq", 'any(.. | objects; .type | IN("media", "mediaInline", "mediaSingle", "mediaGroup"))',
                      data=json.dumps(previous).encode()).strip() == b"false",
            "the stored report has media that must be preserved")


def baseline_current(repo, branch, revision):
    try:
        return default_branch(repo) == branch and baseline_revision(repo, branch) == revision
    except FAILED_READ:
        return False


def prepare_media(binding, slug, manifest, approval, document, work, source, session, issue_id, locked, before_upload, *, jira_has_pr):
    pr, head, repo, number, review = source
    try:
        *_, default, pairs = selection(binding, slug, manifest, document, work, source=source, approval=approval)
    except (StaleReview, DestinationChanged):
        raise
    except FAILED_READ:
        print("jira-summary: no eligible verified images", file=sys.stderr)
        return 0

    site, actor, header = session
    prepared = []
    for fid, state, _, item, data, digest, revision, regression, caption in sorted(pairs, key=lambda pair: pair[1] == "head"):
        if state == "head" and regression and not any(f == fid and s == "base" for f, s, *_ in prepared):
            print("jira-summary: regression baseline was not confirmed; text only", file=sys.stderr)
            continue
        if state == "base" and not baseline_current(repo, default, revision):
            print("jira-summary: regression baseline changed; text only", file=sys.stderr)
            continue
        name = f"review-{fid}-{state}-{digest}.png"
        try:
            media = confirmed_file(binding["key"], slug, name, data, digest, (site, actor), issue_id,
                                   session=session, locked=locked, before_upload=before_upload)
        except (StaleReview, DestinationChanged, UncertainWrite):
            raise
        except FAILED_READ:
            print("jira-summary: capture verification unavailable before upload", file=sys.stderr)
            continue
        prepared.append((fid, state, item, name, data, digest, media, revision, regression, caption))

    attached = 0
    if prepared:
        inventory = attachment_inventory(binding["key"], site, issue_id, header=header)
        confirmed = []
        for pair in prepared:
            _, _, _, name, data, digest, media, _, _, _ = pair
            matches = [entry for entry in inventory if entry["filename"] == name]
            try:
                require(len(matches) == 1 and attachment_proof(site, actor, header, matches[0], name, data, digest) == media,
                        "attachment proof changed")
            except DestinationChanged:
                raise
            except FAILED_READ:
                print("jira-summary: stored attachment could not be reconfirmed; text only", file=sys.stderr)
            else:
                confirmed.append(pair)
        complete = set()
        for fid, state, _, _, _, _, _, revision, _, _ in confirmed:
            if state == "base" and any(row[0] == fid and row[1] == "head" for row in confirmed):
                if baseline_current(repo, default, revision):
                    complete.add(fid)
        for fid, state, item, _, _, _, media, _, regression, caption in confirmed:
            if regression and fid not in complete:
                print("jira-summary: regression pair incomplete after readback; text only", file=sys.stderr)
                continue
            attach_media(item, media, caption)
            attached += 1
    revalidate(pr, binding["key"], head, repo, number, review, work, jira_has_pr=jira_has_pr)
    return attached


def bound_review(plan, key, work, jira_has_pr):
    review_pr = plan["review_pr"]
    require(review_pr in [f'https://github.com/{plan["repository"]}/pull/{n}' for n in plan["pull_requests"]],
            "review PR differs from dispatch", StaleReview)
    source = source_review(review_pr, key, plan["revision"], work, jira_has_pr=jira_has_pr)
    review = source[-1]
    require(str(review["id"]) == plan["review_id"] and review["home"] == plan["review_home"]
            and hashlib.sha256(review["body"].encode()).hexdigest() == plan["review_body_sha256"],
            "latest trusted review differs from dispatch", StaleReview)
    return source


def review_questions(document):
    normalized = json.loads(run_bytes("jq", "-L", str(HERE), 'include "summary-content"; bare_mentions',
                                      data=json.dumps(document).encode()))
    questions = Counter()
    for block in normalized["content"]:
        title = title_without_status(block)
        if title not in (*CRITERIA, *FINDINGS):
            continue
        criteria = title in CRITERIA
        criteria_title = CRITERIA[title in (CRITERIA[1], FINDINGS[1])]
        for items in block.get("content", []):
            if items.get("type") == "heading":
                criteria = text(items) in CRITERIA_QUESTIONS
            if items.get("type") != "bulletList":
                continue
            for item in items.get("content", []):
                question = (item.get("content") or [{}])[0]
                wording = text(question)
                if wording.startswith("ℹ️ (question):") or (criteria and "?" in wording):
                    questions[(criteria_title if criteria else title, json.dumps(question, sort_keys=True))] += 1
    return questions


# The labels of the paragraph that names a question discussed after the previous report
# (rules/code-review/review-rounds.md *A finding discussed after the previous report is not reported again*).
DISCUSSED_LABELS = ("Discussed after the previous review:", "Projednáno po minulém kole:")


# The verification result every discussed entry carries, and the evidence a claim that fails it carries
# (rules/code-review/review-rounds.md, the claim in the reply is verified, never repeated).
DISCUSSED_RESULT = re.compile(r"(?:Verification|Ověření): (?P<result>holds in part|does not hold|holds|decision|platí jen zčásti|neplatí|platí|rozhodnutí)(?=[ .,:—-]|$)")
DISCUSSED_FAILED = ("holds in part", "does not hold", "platí jen zčásti", "neplatí")
DISCUSSED_EVIDENCE = re.compile(r"(?:Evidence: ran|Důkaz: spuštěno) \S.*(?:expected|očekáváno): \S.*(?:actual|skutečně): \S")


def discussed_paragraphs(document):
    """Each discussed-entry paragraph: its wording and the links it carries."""
    entries = []

    def visit(node):
        if node.get("type") == "paragraph":
            wording = " ".join(text(node).split())
            if wording.startswith(DISCUSSED_LABELS):
                links = [mark.get("attrs", {}).get("href", "") for child in node.get("content", [])
                         for mark in child.get("marks", []) if mark.get("type") == "link"]
                entries.append((wording, links))
            return
        for child in node.get("content", []):
            if isinstance(child, dict):
                visit(child)

    visit(document)
    return entries


def discussed_entries(document, plan):
    """The wording of each discussed-entry paragraph that links one answering comment on this task."""
    comment_links = [re.escape(plan["issue"]) + r"\?focusedCommentId=[1-9][0-9]*"] + [
        re.escape(f'https://github.com/{plan["repository"]}/pull/{number}') + r"#(?:issuecomment-|discussion_r|pullrequestreview-)[1-9][0-9]*"
        for number in plan["pull_requests"]]
    return [wording for wording, links in discussed_paragraphs(document)
            if any(re.fullmatch(pattern, link) for pattern in comment_links for link in links)]


def discussed_entries_verified(document, plan):
    """Every discussed entry states its verification result. A claim that does not hold, or holds only in part,
    carries the run evidence: what ran, the expected and the actual result, and a link to the test or the
    reproducer file at the reviewed head."""
    head = re.escape(f'https://github.com/{plan["repository"]}/blob/{plan["revision"]}/') + r"[A-Za-z0-9._~%/-]+#L[1-9][0-9]*"
    for wording, links in discussed_paragraphs(document):
        result = DISCUSSED_RESULT.search(wording)
        if result is None:
            return False
        if result.group("result") in DISCUSSED_FAILED and not (
                DISCUSSED_EVIDENCE.search(wording) and any(re.fullmatch(head, link) for link in links)):
            return False
    return True


def question_discussed(question, entries):
    """A dropped question counts as kept when a discussed entry repeats its wording and links the answer."""
    wording = " ".join(text(json.loads(question[1])).removeprefix("ℹ️ (question):").split())
    return bool(wording) and any(wording in entry for entry in entries)


def write_questions_state(path, state):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as output:
        try:
            output.write(json.dumps(state, separators=(",", ":")).encode())
            output.flush()
            os.fsync(output.fileno())
            os.replace(output.name, path)
            directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(directory)
            finally:
                os.close(directory)
        finally:
            Path(output.name).unlink(missing_ok=True)


def publish_questions(input_target, wiki_path, report_updated):
    """Create one top-level ADF comment and retain its ID without publishing a marker."""
    stage = "questions-context"
    try:
        slug = Path(os.environ["AUDIT_TRAIL_FILE"]).stem
        with locked_ledger(slug, writable=True) as (file, ledger), tempfile.TemporaryDirectory() as temporary:
            plan = publication_context(context_file(file))
            destination = re.fullmatch(ISSUE, plan["issue"])
            require(destination and re.fullmatch(UPDATED, report_updated), "questions require a bound review report")
            site, key = destination.groups()
            actor, issue_id = (plan[field] for field in ("actor", "issue_id"))
            if plan["mode"] == "operator-edit":
                report_id = plan["comment_id"]
            else:
                require(plan["mode"] == "create" and plan["report_mode"] == "new", "questions require a bound review report")
                receipt = publication_context(file.with_suffix(".jira-report.json"))
                require(receipt["wiki_sha256"] == plan["wiki_sha256"] and receipt["issue"] == plan["issue"]
                        and receipt["actor"] == actor and receipt["revision"] == plan["revision"], "report receipt does not match the dispatch")
                report_id = receipt["comment_id"]
            require(input_target in (key, plan["issue"]) and re.fullmatch(ID, issue_id) and re.fullmatch(ID, report_id)
                    and re.fullmatch(r"[A-Za-z0-9:_-]+", actor) and re.fullmatch(r"(?:[0-9a-f]{40}|[0-9a-f]{64})", plan["revision"]),
                    "questions differ from the bound report")
            wiki = sys.stdin.buffer.read(65537) if wiki_path == "-" else private_bytes(Path(wiki_path).absolute(), 65536, "wiki")
            wiki_digest = hashlib.sha256(wiki).hexdigest()
            require(0 < len(wiki) <= 65536 and wiki_digest == plan["questions_sha256"], "questions differ from the approved draft")
            draft = Path(temporary) / "questions.wiki"
            draft.write_bytes(wiki)
            checker = HERE.parent.parent / "pr-summary" / "scripts" / "check-jira-comment.php"
            run_bytes("php", str(checker), "--questions-only", "--product-owner", plan.get("product_owner", "none"),
                      "--author", plan["review_author"], str(draft))
            document = wiki_document(wiki)
            _, _, header = authenticated_identity(site, actor)
            path, service_desk = issue_comment_path(site, key, issue_id, header)
            report = fetch(site, path + "/" + report_id, header)
            check_comment(report, report_id, actor, None, service_desk=service_desk, updated=report_updated)
            require(expected_summary(report["body"]), "questions require the verified main report")
            stored_marker(report["body"], actor_digest())
            if "report_mode" in plan:
                opening = report["body"]["content"][0]
                mentions = lambda adf: set(json.loads(run_bytes("jq", '[.. | objects | select(.type == "mention") | .attrs.id]',
                                                                 data=json.dumps(adf).encode())))
                require(mentions(document) <= mentions(opening), "the report must name the same question recipients")
            publication = {"issue": plan["issue"], "actor": actor, "report": report_id, "revision": plan["revision"],
                           "report_updated": report_updated}
            fingerprint = hashlib.sha256(json.dumps(publication, sort_keys=True).encode()).hexdigest()
            binding = {**publication, "questions": wiki_digest}
            state_path = file.with_name(f"{slug}.questions-{fingerprint}.json")
            require(not run_bytes("git", "ls-files", "--", str(state_path)).strip(), "questions state is tracked")
            target = f"jira review questions {site}/{key}/{report_id}/{fingerprint}"
            stage = "questions-snapshot"
            comments, before = comment_snapshot(site, path, header)
            if state_path.exists() or state_path.is_symlink():
                state = publication_context(state_path)
                require(state["binding"] == binding and isinstance(state["before"], list), "questions state does not match the review")
                known = state.get("comment")
                if known is None:
                    matches = [str(comment["id"]) for comment in comments if str(comment["id"]) not in state["before"]
                               and comment.get("parentId") is None
                               and comment_mismatch(comment, str(comment["id"]), actor, document, service_desk=service_desk) is None]
                    require(len(matches) == 1, "an earlier question publication is unresolved")
                    known = matches[0]
                action = "recovered"
            else:
                state = {"binding": binding, "before": sorted(before)}
                write_questions_state(state_path, state)
                durable_intent(file, ledger, target, "top-level question comment intent; no automatic retry")
                stage = "questions-create"
                reply = send_comment(site, path, header, document, "POST", 201)
                known = str(reply["id"])
                require(re.fullmatch(ID, known) and known not in before, "Jira returned no new comment identity")
                action = "created"
            require(re.fullmatch(ID, known) and known != report_id, "invalid questions comment identity")
            stage = "questions-readback"
            readback_comment(site, path + "/" + known, header, known, actor, document, service_desk=service_desk)
            write_questions_state(state_path, {**state, "comment": known})
            link = plan["issue"] + "?focusedCommentId=" + known
            durable_record(file, ledger, link, 0, "top-level questions, exact ADF verified")
            print(link)
            print(f"action={action} id={known} state={state_path}", file=sys.stderr)
            return 0
    except FAILED_READ:
        print(f"jira-summary: {stage}; reconcile the questions state before retrying", file=sys.stderr)
        return 3


def publish(input_target, wiki_path, comment_id, previous_path, manifest, slug):
    stage = "publication-context"
    known = ""
    response_status = ""
    action = "updated" if comment_id else "created"
    try:
        slug = slug or Path(os.environ["AUDIT_TRAIL_FILE"]).stem
        with locked_ledger(slug, writable=True) as locked, tempfile.TemporaryDirectory() as temporary:
            file, ledger = locked
            work = Path(temporary)
            plan = publication_context(context_file(file))
            common = {"mode", "issue", "issue_id", "actor", "wiki_sha256", "repository", "pull_requests", "revision", "criteria", "review_author"}
            previous_field = "previous_sha256" if previous_path else "previous_updated"
            edit = {"comment_id", previous_field}
            with_media = bool(manifest)
            require(not (with_media and previous_path), "a legacy edit cannot add media")
            mode = plan.get("report_mode")
            require(mode in (None, "update" if comment_id else "new"), "report decision does not match the operation")
            review_fields = MEDIA_BINDING if with_media or (not comment_id and mode is None) else REVIEW_BINDING
            review_bound = with_media or not comment_id or mode == "update"
            expected = common | (edit if comment_id else set()) | (review_fields if review_bound else set())
            optional = {"documentation_links", "product_owner", "questions_sha256", "report_mode", "tester"}
            require(set(plan) - optional == expected, "unexpected publication context fields")
            if "questions_sha256" in plan:
                require((comment_id or mode == "new") and re.fullmatch(DIGEST, plan["questions_sha256"]), "invalid approved questions digest")
            documentation = plan.get("documentation_links", [])
            require(isinstance(documentation, list) and all(isinstance(url, str) for url in documentation), "invalid documentation links")
            require(isinstance(plan.get("product_owner", "none"), str), "invalid product owner")
            require(isinstance(plan.get("tester", "none"), str), "invalid tester")
            destination = re.fullmatch(ISSUE, plan["issue"])
            issue_id, actor = plan["issue_id"], plan["actor"]
            require(destination and re.fullmatch(ID, issue_id) and re.fullmatch(r"[A-Za-z0-9:_-]+", actor)
                    and plan.get("comment_id", "") == comment_id
                    and plan["mode"] == ("operator-edit" if comment_id else "create"), "invalid publication context")
            if comment_id:
                require(re.fullmatch(ID, comment_id) and re.fullmatch(DIGEST if previous_path else UPDATED, plan[previous_field]),
                        "invalid edit binding")
                operation = f'edit/{comment_id}/{plan[previous_field]}'
            else:
                operation = f'create/{plan["review_home"]}/{plan["review_id"]}'
            if review_bound:
                require(plan["review_home"] in ("review", "comment") and re.fullmatch(ID, plan["review_id"])
                        and ("qa_sha256" not in expected or re.fullmatch(DIGEST, plan["qa_sha256"]))
                        and re.fullmatch(DIGEST, plan["review_body_sha256"]),
                        "invalid media review binding")
            site, key = destination.groups()
            stage = "destination"
            require(input_target in (key, plan["issue"]), "Jira target differs from dispatch")
            target = f"jira summary publication {site}/{key}/{issue_id}/{operation}"
            stage = "prior-attempt"
            publication_guard(ledger, site, key, target, issue_id)
            stage = "approved-wiki"
            if wiki_path == "-":
                wiki = sys.stdin.buffer.read(65537)
                require(0 < len(wiki) <= 65536 and hashlib.sha256(wiki).hexdigest() == plan["wiki_sha256"],
                        "stdin differs from publication context")
            else:
                wiki = read_pinned(Path(wiki_path).absolute(), plan["wiki_sha256"])
            check_wiki(wiki, plan, work)
            stage = "identity"
            session = authenticated_identity(site, actor)
            require(session[:2] == (site, actor), "unexpected Jira session")
            _, _, header = session
            digest = actor_digest()
            stage = "issue"
            path, service_desk = issue_comment_path(site, key, issue_id, header)
            reserved = False
            evidence = "wiki SHA-256 " + plan["wiki_sha256"]
            source = None

            def reserve():
                nonlocal reserved
                if not reserved:
                    try:
                        durable_intent(file, ledger, target, "publication reserved; " + evidence)
                    except FAILED_READ as error:
                        raise UncertainWrite("publication intent could not be made durable") from error
                    reserved = True

            before = set()
            keep_opening = "questions_sha256" in plan
            if comment_id:
                stage = "previous-comment"
                path += "/" + comment_id
                stored = fetch(site, path, header)
                updated = plan.get("previous_updated")
                previous = json.loads(read_pinned(Path(previous_path).absolute(), plan["previous_sha256"], True)) if previous_path else None
                check_comment(stored, comment_id, actor, previous, service_desk=service_desk, updated=updated)
                previous = stored["body"]
                marker = stored_marker(previous, digest)
                if mode == "update":
                    stage = "stored report revision"
                    if " head=" in marker:
                        require(re.search(r' head=(?:[0-9a-f]{40}|[0-9a-f]{64})$', marker),
                                "the bound report revision is unavailable")
                        marker = re.sub(r' head=(?:[0-9a-f]{40}|[0-9a-f]{64})$', f' head={plan["revision"]}', marker)
                    else:
                        report_headers = run_bytes("jq", "-r", '.content[] | select(.type == "paragraph") | [.content[].text // ""] | join("")',
                                                   data=json.dumps(previous).encode()).decode().splitlines()
                        require(any(re.fullmatch(r'Reviewed revision: (?:[0-9a-f]{40}|[0-9a-f]{64})', header)
                                    for header in report_headers), "the bound report revision is unavailable")
                        marker += f' head={plan["revision"]}'
                document = wiki_document(marked_wiki(wiki, marker))
                require(expected_summary(previous), "prior body is not a review summary")
                if updated is not None:
                    previous_questions = review_questions(previous)
                    current_questions = review_questions(document)
                    stage = "prior questions must keep their exact text"
                    discussed = discussed_entries(document, plan)
                    require(all(count <= current_questions[question] or question_discussed(question, discussed)
                                for question, count in previous_questions.items()),
                            "repeat review changed the original questions")
                if not with_media and any(same_stored_body(previous, candidate, include_media=bool(previous_path))
                                          for candidate in (document, present_review_summary(document, keep_opening=keep_opening))):
                    print(plan["issue"] + "?focusedCommentId=" + comment_id)
                    print("action=unchanged id=" + comment_id, file=sys.stderr)
                    return 0
                if not previous_path and not with_media:
                    stage = "previous-comment media must be preserved"
                    require_stored_media_preserved(previous)
                evidence += " prior " + plan[previous_field]
            else:
                marker = "cr-comment:actor=" + digest
                if mode == "new":
                    marker += f' head={plan["revision"]}'
                document = wiki_document(marked_wiki(wiki, marker))
                stage = "comment-snapshot"
                comments, _ = comment_snapshot(site, path, header)
                if mode is None:
                    reject_duplicate(comments, document)

            stage = "discussed entries"
            require(discussed_entries_verified(document, plan),
                    "a discussed entry carries no verification result, or a claim that does not hold carries no run evidence")
            if review_bound:
                def jira_has_pr(pr):
                    return issue_has_pull_request(site, key, issue_id, header, pr)

                stage = "review"
                source = bound_review(plan, key, work, jira_has_pr)
                pr, head, repo, number, original = source
                evidence += f' review {original["home"]}/{original["id"]} at {head}'
                stage = "media"

                def before_upload():
                    revalidate(pr, key, head, repo, number, original, work, jira_has_pr=jira_has_pr)
                    if comment_id:
                        check_comment(fetch(site, path, header), comment_id, actor, previous, service_desk=service_desk, updated=updated)
                    reserve()

                attached = 0
                if with_media:
                    attached = prepare_media({"site": site, "key": key, "account": actor}, slug, manifest, plan["qa_sha256"], document,
                                             work, source, session, issue_id, locked, before_upload, jira_has_pr=jira_has_pr)
                if with_media and comment_id and not previous_path and not attached:
                    stage = "previous-comment media must be preserved"
                    require_stored_media_preserved(previous)
                    stage = "review"
                if not comment_id:
                    stage = "comment-snapshot"
                    comments, before = comment_snapshot(site, path, header)
                    if mode is None:
                        reject_duplicate(comments, document)
                stage = "review"
                revalidate(pr, key, head, repo, number, original, work, jira_has_pr=jira_has_pr)
                if comment_id and not reserved and same_stored_body(previous, present_review_summary(document, keep_opening=keep_opening)):
                    print(plan["issue"] + "?focusedCommentId=" + comment_id)
                    print("action=unchanged id=" + comment_id, file=sys.stderr)
                    return 0

            document = present_review_summary(document, keep_opening=keep_opening)
            stage = "comment-intent"
            reserve()
            durable_intent(file, ledger, target, action + " comment intent; no automatic retry")
            if comment_id:
                stage = "previous-comment"
                check_comment(fetch(site, path, header), comment_id, actor, previous, service_desk=service_desk, updated=updated)
                known = comment_id
            stage = "comment-response"
            try:
                reply = (put_comment(site, path, header, document) if comment_id
                         else send_comment(site, path, header, document, "POST", 201))
                candidate = str(reply["id"])
                require(re.fullmatch(ID, candidate) and candidate not in before and (not comment_id or candidate == comment_id),
                        "Jira response did not identify the expected comment")
            except FAILED_READ as error:
                if isinstance(error, CommentResponseError):
                    response_status = str(error.status)
                if not comment_id:
                    raise
                stage = "known-comment"
                durable_record(file, ledger, target, 3, "response unconfirmed for named comment " + known
                               + ((" HTTP " + response_status) if response_status else ""))
            else:
                known = candidate
                stage = "known-comment"
                durable_record(file, ledger, target, 0, "response identified comment " + known)
            if not comment_id:
                path += "/" + known
            stage = "comment-readback"
            readback_comment(site, path, header, known, actor, document, service_desk=service_desk)
            link = plan["issue"] + "?focusedCommentId=" + known
            durable_record(file, ledger, link, 0, action + ", exact ADF verified")
            durable_record(file, ledger, target, 0, "publication verified")
            if mode == "new" and "questions_sha256" in plan:
                write_questions_state(file.with_suffix(".jira-report.json"),
                                      {"comment_id": known, **{key: plan[key] for key in ("wiki_sha256", "issue", "actor", "revision")}})
            print(link)
            print("action=" + action + " id=" + known, file=sys.stderr)
            return 0
    except StaleReview:
        stage = "review"
    except CommentReadbackError as error:
        stage = str(error)
    except FAILED_READ:
        pass
    print("jira-summary: " + stage + ((" status=" + response_status) if response_status else "")
          + ((" id=" + known) if known else ""), file=sys.stderr)
    return 3


if __name__ == "__main__":
    if len(sys.argv) == 5 and sys.argv[1] == "--questions-only":
        sys.exit(publish_questions(*sys.argv[2:]))
    elif len(sys.argv) == 5 and sys.argv[1] in ("--prepare-edit", "--prepare-create"):
        try:
            prepare_report(*sys.argv[2:], edit=sys.argv[1] == "--prepare-edit")
        except FAILED_READ as error:
            print("jira-summary: edit publication context unavailable" + (": " + str(error) if isinstance(error, Unconfirmed) else ""), file=sys.stderr)
            sys.exit(3)
    elif len(sys.argv) == 6 and sys.argv[1] == "--snapshot-edit":
        try:
            snapshot_edit(*sys.argv[2:])
        except CommentReadbackError as error:
            print("jira-summary: " + str(error), file=sys.stderr)
            sys.exit(3)
        except FAILED_READ:
            print("jira-summary: edit snapshot unavailable", file=sys.stderr)
            sys.exit(3)
    elif len(sys.argv) == 4 and sys.argv[1] == "--guard-legacy":
        try:
            guard_legacy(*sys.argv[2:])
        except FAILED_READ:
            sys.exit(3)
    elif len(sys.argv) == 7:
        sys.exit(publish(*sys.argv[1:]))
    else:
        sys.exit(1)
