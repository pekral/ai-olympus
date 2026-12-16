"""Prepare a Jira summary from verified images of the current published GitHub review."""
import hashlib
import json
import re
import subprocess
import sys
from pathlib import Path

from jira_attachment_media import DestinationChanged, Unconfirmed, require, run_bytes, run_cli
from jira_review_media import HERE, SHARED, canonical_png, find_item, finding_text, review_language

GITHUB = HERE.parent.parent / "code-review-github" / "scripts"
PULL = r"https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/pull/([1-9][0-9]*)"
PULL_LINK = re.compile(r"""(?<![/@%])https://github\.com/[^\s<>()\[\]"'{}]+""", re.IGNORECASE)
PULL_TARGET = re.compile("(" + PULL + r")(?:/(?:files|commits(?:/[a-f0-9]{7,40})?|checks))?/?(?:[?#]\S*)?", re.IGNORECASE)


class StaleReview(Unconfirmed):
    """The source of the complete summary changed before publication."""


def references_pull_request(node, pr):
    if not isinstance(node, dict):
        return False
    kind = node.get("type")
    if kind == "text":
        urls = [mark.get("attrs", {}).get("href") for mark in node.get("marks", []) if mark.get("type") == "link"]
        if not urls:
            urls = [match[0].rstrip(".,;!:?") for match in PULL_LINK.finditer(node.get("text", ""))]
    elif kind in ("inlineCard", "blockCard", "embedCard"):
        urls = [node.get("attrs", {}).get("url")]
    else:
        return any(references_pull_request(child, pr) for child in node.get("content", []))

    return any(isinstance(url, str) and (match := PULL_TARGET.fullmatch(url)) is not None
               and match[1].casefold() == pr.casefold() for url in urls)


def current_head(pr, key, head, *, jira_has_pr=None):
    value = json.loads(run_cli("gh", "pr", "view", pr, "--json", "url,headRefOid,title,isCrossRepository"))
    require(value["url"] == pr and value["headRefOid"] == head and value["isCrossRepository"] is False,
            "pull request head or repository changed", StaleReview)
    title_has_key = re.search(r"(?<![A-Z0-9_-])" + re.escape(key) + r"(?![A-Z0-9_-])", value["title"])
    require(title_has_key or (jira_has_pr is not None and jira_has_pr(pr)), "pull request is not linked to the Jira source", StaleReview)


def current_review(repo, number, head, work):
    # The GitHub CLI returns review bodies via stdout. Only a private file, never jq argv, contains those bodies.
    pages = json.loads(run_cli("gh", "api", "--hostname", "github.com", "--paginate", "--slurp", f"repos/{repo}/pulls/{number}/reviews?per_page=100"))
    reviews = [{"id": r["id"], "body": r["body"], "state": r["state"], "commit": r["commit_id"], "submittedAt": r["submitted_at"],
                "author": r["user"]["login"], "authorAssociation": r["author_association"]} for page in pages for r in page]
    pages = json.loads(run_cli("gh", "api", "--hostname", "github.com", "--paginate", "--slurp", f"repos/{repo}/issues/{number}/comments?per_page=100"))
    comments = [{"id": c["id"], "body": c["body"], "createdAt": c["created_at"], "author": c["user"]["login"],
                 "authorAssociation": c["author_association"]} for page in pages for c in page]
    source = work / "pull.json"
    source.write_text(json.dumps({"reviews": reviews, "comments": comments}))
    selected = json.loads(run_cli("jq", "-ec", "-L", str(SHARED), 'include "review-trust"; newest_trusted_report', str(source)))
    if selected["home"] == "review":
        require(selected["state"] in ("APPROVED", "COMMENTED", "CHANGES_REQUESTED") and selected["commit"] == head,
                "the latest trusted review is not active on this head", StaleReview)
    else:
        report = work / "legacy-review.md"
        report.write_text(selected["body"])
        try:
            header = json.loads(run_cli("bash", str(SHARED / "extract-findings.sh"), "--header", "--input", str(report)))
            require(header["revision"] == head, "the latest trusted review is not on this head", StaleReview)
        except (KeyError, ValueError, TypeError, OSError, subprocess.SubprocessError) as reason:
            raise StaleReview("the latest legacy review has no verified revision") from reason
    return selected


def revalidate(pr, key, head, repo, number, review, work, *, jira_has_pr=None):
    try:
        current_head(pr, key, head, jira_has_pr=jira_has_pr)
        require(current_review(repo, number, head, work) == review, "the accepted review changed")
    except (Unconfirmed, KeyError, ValueError, TypeError, OSError, subprocess.SubprocessError) as reason:
        raise StaleReview("the accepted review could not be reconfirmed") from reason


def accepted_records(review, repo, number, work):
    source = work / "accepted.json"
    home = "comments" if review.get("home") == "comment" else "reviews"
    source.write_text(json.dumps({home: [review]}))
    report = work / "review.md"
    report.write_text(run_cli("bash", str(SHARED / "cr-header.sh"), "--report", str(source)))
    lines = run_cli("bash", str(SHARED / "extract-findings.sh"), "--round", "--repo", repo, "--pr", number, "--input", str(report))
    return [json.loads(line) for line in lines.splitlines()], report.read_text()


def caption(capture, sentence, language):
    return capture["prefix"][language] + " – " + capture[sentence]


def reviewed_asset(body, pr, repo, number, head, entry, capture, data):
    name = head[:12] + "-" + entry["finding_id"] + "-" + entry["state"]
    if "preview" in capture:
        name += "-annotated-" + capture["preview"]["sha256"][:12]
    name += ".png"
    path = "pr-" + number + "/" + name
    prefix = "https://github.com/" + repo + "/blob/"
    urls = []
    # The GitHub review has its own language, so either caption of the approved capture may be the one it shows.
    for text in dict.fromkeys(caption(capture, "observed_review", language) for language in ("cs", "en")):
        pattern = (r"^\*\*" + re.escape(text) + r"\*\*\n!\[" + re.escape(text) + r"\]\(("
                   + re.escape(prefix) + r"([0-9a-f]{40})/" + re.escape(path) + r"\?raw=true)\)$")
        urls += re.findall(pattern, body, re.M)
    require(len(urls) == 1, "the trusted review does not show the screenshot exactly once under its bold caption")
    url, commit = urls[0]
    run_cli("bash", str(GITHUB / "upload-review-asset.sh"), "verify", pr, url)
    endpoint = f"repos/{repo}/contents/{path}?ref={commit}"
    size = run_cli("gh", "api", "--hostname", "github.com", endpoint, "--jq", 'select(.type=="file")|.size').strip()
    require(size == str(len(data)), "GitHub asset size differs from the approved crop")
    # A binary body needs the plain raw media type: gh exits 1 with "transform: short source buffer" on the +json one.
    raw = run_bytes("gh", "api", "--hostname", "github.com", endpoint, "-H", "Accept: application/vnd.github.raw")
    require(hashlib.sha256(raw).digest() == hashlib.sha256(data).digest(), "GitHub asset bytes differ from the approved crop")


def finding_item(document, pr, head, record, kind):
    require(isinstance(record["line"], int) and record["line"] > 0, "finding has no reviewed code location")
    args = ["php", str(HERE.parent.parent / "pr-summary/scripts/pr-code-link.php"), pr, record["file"], str(record["line"])]
    links = {run_cli(*args).strip(), run_cli(*args, head).strip()}

    linked = []

    def matches(paragraph):
        content = paragraph["content"]
        if not finding_text(paragraph).startswith("(" + kind + "):"):
            return False
        hrefs = [m.get("attrs", {}).get("href") for m in content[-1].get("marks", []) if m.get("type") == "link"]
        linked.extend(href for href in hrefs if href not in linked)
        return any(href in links for href in hrefs)

    try:
        return find_item(document, matches)
    except Unconfirmed as refusal:
        if linked and not any(href in links for href in linked):
            raise Unconfirmed("the finding link line does not match the record line: the record puts the finding at "
                              + record["file"] + ":" + str(record["line"]) + ", the summary links " + ", ".join(linked)) from refusal
        raise


def source_review(pr, key, head, work, *, jira_has_pr=None):
    target = re.fullmatch(PULL, pr)
    require(target and re.fullmatch(r"[0-9a-f]{40}", head), "invalid review target", StaleReview)
    repo, number = target.groups()
    run_cli("bash", str(SHARED / "assert-current-repo.sh"), pr)
    current_head(pr, key, head, jira_has_pr=jira_has_pr)
    return pr, head, repo, number, current_review(repo, number, head, work)


def default_branch(repo):
    return run_cli("gh", "api", "--hostname", "github.com", "repos/" + repo, "--jq", ".default_branch").strip()


def baseline_revision(repo, branch):
    return run_cli("gh", "api", "--hostname", "github.com", f"repos/{repo}/branches/{branch}", "--jq", ".commit.sha").strip()


def reason_of(error):
    """The concrete reason a step of the media selection failed, in one line."""
    if isinstance(error, subprocess.CalledProcessError):
        stderr = " ".join((error.stderr or b"").decode(errors="replace").split())[:200]
        return Path(str(error.cmd[0])).name + " exited " + str(error.returncode) + (": " + stderr if stderr else "")
    if isinstance(error, subprocess.TimeoutExpired):
        return Path(str(error.cmd[0])).name + " timed out"
    if isinstance(error, (KeyError, IndexError)):
        return "a required field is missing: " + repr(error.args[0] if error.args else "")
    return str(error) or type(error).__name__


def selection(binding, slug, manifest, document, work, *, approval, source=None):
    key = binding["key"]
    qa_path = str(Path(manifest).with_name(slug + ".screenshot-evidence.json"))
    qa = json.loads(run_cli("bash", str(SHARED / "screenshot-guard.sh"), "evidence", qa_path, slug, approval))
    require(qa.get("jira_source") == f'https://{binding["site"]}/browse/{key}',
            "Jira target differs from the original QA assignment", DestinationChanged)
    if source is None:
        source = source_review(qa["target"], key, qa["reviewed_head"], work)
    pr, head, repo, number, review = source
    require((qa["target"], qa["reviewed_head"]) == (pr, head), "capture is from a different PR or head", StaleReview)
    try:
        records, report = accepted_records(review, repo, number, work)
    except (KeyError, ValueError, TypeError, OSError, subprocess.SubprocessError) as reason:
        raise StaleReview("the accepted review could not be parsed") from reason
    entries = json.loads(run_cli("bash", str(SHARED / "screenshot-guard.sh"), "manifest", manifest, slug))["accepted"]
    visible = review["body"].split("\n<!-- cr-review-meta\n")[0]
    testing = re.search(r"^## Interactive testing\n((?:(?!^## ).)*)", report, re.M | re.S)
    require(testing, "no interactive testing section in the accepted review")
    failed = set()
    for line in testing[1].splitlines():
        cells = [cell.strip() for cell in line.split("|")]
        if len(cells) >= 5 and cells[3] in ("Failed", "Not met"):
            failed.add((cells[1], cells[2]))
    pairs = []
    default = default_branch(repo)
    items, texts, failures = {}, {}, {}
    for entry in entries:
        fid = entry["finding_id"]
        found = [r for r in records if r["finding_id"] == fid and r["revision"] == head and r["status"] == "new" and r["security"] is False]
        if len(found) != 1:
            failures[fid] = ("finding_id " + fid + " is not a new, non-security finding of the reviewed head in the published review record (record ids: "
                             + (", ".join(r["finding_id"] for r in records) or "none") + "); a capture carries the r- id that the record gives its finding")
            continue
        try:
            item = finding_item(document, pr, head, found[0], entry["finding_type"])
            texts[fid] = "".join(node.get("text", "") for node in item["content"][0]["content"])
            items[fid] = item
        except (Unconfirmed, KeyError, IndexError, TypeError, ValueError, OSError, subprocess.SubprocessError) as reason:
            failures[fid] = reason_of(reason)
    # The screenshot guard approves the captures, so the GitHub review and this summary apply the same rules.
    review_path = work / "review.json"
    review_path.write_text(json.dumps({
        "findings": [{"finding_id": r["finding_id"], "file": r["file"], "line": r["line"], "text": texts.get(r["finding_id"], "")} for r in records],
        "failed_steps": [{"step": step, "viewport": viewport} for step, viewport in sorted(failed)]}))
    judged = json.loads(run_cli("bash", str(SHARED / "screenshot-guard.sh"), "evidence", qa_path, slug, approval,
                                "--review", str(review_path)))
    approved_captures = judged["approved"]
    for refusal in judged["refused"]:
        if refusal["finding_id"] in failures:
            continue
        print("Jira media: " + refusal["finding_id"] + ": " + refusal["reason"] + "; the finding stays text only", file=sys.stderr)
    language = review_language(document)

    def approved(entry):
        fid, state, kind = entry["finding_id"], entry["state"], entry["finding_type"]
        candidates = [r for r in records if r["finding_id"] == fid and r["revision"] == head and r["status"] == "new" and r["security"] is False]
        captures = [c for c in approved_captures if c["finding_id"] == fid and c["state"] == state]
        require(len(candidates) == 1, failures.get(fid, "finding_id " + fid + " is absent or ambiguous in the published review record"))
        require(len(captures) == 1, "the independent evidence approves " + str(len(captures)) + " captures of the " + state
                + " state of " + fid + ", one is required; a refusal reason of the screenshot guard is printed above when it refused them")
        capture = captures[0]
        step = (capture["step"], capture["viewport"])
        require(capture["finding_type"] == kind and capture["file"] == entry["file"], "capture is not the failed interactive step")
        require(capture["observed"] == entry["observed"] and capture["observed_review"] == entry["observed_review"],
                "the state sentence of the manifest differs from the independent capture")
        if state == "base":
            require(entry["default_branch"] == default and capture["revision"] == baseline_revision(repo, default), "baseline has changed")
        require(fid in items, failures.get(fid, "the published finding is absent from the summary"))
        data = canonical_png(slug, entry["file"], capture["sha256"])
        digest = capture["sha256"]
        if "preview" in capture:
            preview = capture["preview"]
            data = run_bytes("php", str(SHARED / "annotate-screenshot.php"), digest, json.dumps(preview["arrows"]), preview["sha256"], data=data)
            digest = preview["sha256"]
        reviewed_asset(visible, pr, repo, number, head, entry, capture, data)
        return (fid, state, step, items[fid], data, digest, capture["revision"], capture["regression"],
                caption(capture, "observed", language))

    for entry in entries:
        try:
            pairs.append(approved(entry))
        except (Unconfirmed, KeyError, TypeError, ValueError, OSError, subprocess.SubprocessError) as reason:
            print("Jira media: " + entry["finding_id"] + " (" + entry["state"] + "): " + reason_of(reason) + "; the finding stays text only", file=sys.stderr)
    complete = []
    for fid in dict.fromkeys(p[0] for p in pairs):
        group = [p for p in pairs if p[0] == fid]
        expected = ["base", "head"] if group[0][7] else ["head"]
        if sorted(p[1] for p in group) != expected or len({p[2] for p in group}) != 1:
            print("Jira media: the complete regression pair did not verify; text only", file=sys.stderr)
            continue
        complete.extend(group)
    pairs = complete
    require(pairs, "no matching verified capture")
    require(len({p[0] for p in pairs}) == len({id(p[3]) for p in pairs}), "two findings point to the same summary item")
    return pr, head, repo, number, review, default, pairs
