"""Exercise public upsert with actual Wiki/media tooling and offline tracker responses."""
import base64
from concurrent.futures import ThreadPoolExecutor
from contextlib import nullcontext
import hashlib
import http.client
import json
import os
from pathlib import Path
import re
import runpy
import struct
import subprocess
import sys
import tempfile
import zlib

ROOT = Path(__file__).resolve().parents[3]
SCRIPTS = ROOT / "skills/code-review-jira/scripts"
SHARED = ROOT / "skills/_shared"
SITE, KEY, ISSUE, ACTOR = "example.atlassian.net", "TEST-1", "123", "qa"
URL = f"https://{SITE}/browse/{KEY}"
PULL = "https://github.com/example/project/pull/7"
HEAD, BASE, ASSET = "a" * 40, "b" * 40, "c" * 40
ISSUE_PATH = f"/rest/api/3/issue/{ISSUE}"
BACKEND = "jira-prod-eu-33-as-3.prod.atl-paas.net"
REPORT_LINK_MODES = ("report-link-comment", "report-link-description", "report-link-other", "report-link-label",
                     "report-link-path", "report-link-text-path", "report-link-removed")


def read(path):
    return json.loads(path.read_text())


def save(path, value):
    path.write_text(json.dumps(value))
    path.chmod(0o600)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def issue_result(issue=ISSUE):
    return {"id": issue, "key": KEY, "self": f"https://{BACKEND}/rest/api/3/issue/{issue}"}


def stored_comment(body, actor=ACTOR):
    return {"id": "17", "author": {"accountId": actor}, "jsdPublic": True, "body": body}


def pr_link_adf(node):
    return {"type": "doc", "version": 1, "content": [{"type": "paragraph", "content": [node]}]}


def keep_log(root, name, line):
    with (root / name).open("a") as log:
        log.write(line + "\n")


class Response:
    def __init__(self, code, value, location=None):
        self.status = code
        self.value = value if isinstance(value, bytes) else json.dumps(value).encode()
        self.headers = http.client.HTTPMessage()
        if location is not None:
            self.headers["Location"] = location

    def read(self, count):
        return self.value[:count]


class Connection:
    def __init__(self, host, timeout):
        assert host == SITE and timeout > 0
        self.root = Path(os.environ["JIRA_TEST_ROOT"])
        self.mode = os.environ["JIRA_TEST_MODE"]

    def request(self, method, path, body=None, headers=None):
        credential = base64.b64encode(b"qa@example.test:fixture-token").decode()
        assert headers["Authorization"] == "Basic " + credential
        keep_log(self.root, "calls", f"{method} {path}")
        self.reply = self.get(path) if method == "GET" else self.mutate(method, path, body)

    def get(self, path):
        if path == "/rest/api/3/myself":
            return Response(200, {"accountId": "other" if self.mode == "actor" else ACTOR})
        if path == ISSUE_PATH + "?fields=project":
            project = {"platform": "software", "platform-edit": "business", "unknown-project": "unknown"}.get(self.mode, "service_desk")
            return Response(200, {**issue_result("456" if self.mode == "issue" else ISSUE),
                                  "fields": {"project": {"projectTypeKey": project}}})
        if path == ISSUE_PATH + "?fields=attachment":
            return Response(200, {**issue_result(), "fields": {"attachment": read(self.root / "attachments")}})
        if path == ISSUE_PATH + "?fields=description":
            description = pr_link_adf({"type": "text", "text": "Pull request: " + PULL}) if self.mode == "report-link-description" else None
            return Response(200, {**issue_result(), "fields": {"description": description}})
        if path.startswith(ISSUE_PATH + "/comment?"):
            comments = read(self.root / "comments")
            if self.mode == "report-link-removed":
                snapshot = self.root / "comment-snapshot-count"
                count = int(snapshot.read_text()) if snapshot.exists() else 0
                snapshot.write_text(str(count + 1))
                if count >= 2:
                    comments = [comment for comment in comments if comment["id"] != "15"]
            return Response(200, {"startAt": 0, "total": len(comments) + (self.mode == "partial"), "comments": comments})
        if path in (ISSUE_PATH + "/comment/16", ISSUE_PATH + "/comment/17", ISSUE_PATH + "/comment/18"):
            comments = read(self.root / "comments")
            stored = next((comment for comment in comments if comment["id"] == path.rsplit("/", 1)[-1]), None)
            return Response(200, stored) if stored else Response(404, {})
        content = re.fullmatch(r"/rest/api/3/attachment/content/([1-9][0-9]*)\?redirect=(false|true)", path)
        assert content, path
        number, redirect = content.groups()
        if redirect == "false":
            record = self.root / ("attachment-" + number)
            if self.mode == "late-base" and number == "40":
                observed = self.root / "baseline-observed"
                if observed.exists():
                    return Response(200, b"")
                observed.touch()
            return Response(200, record.read_bytes())
        return Response(303, b"", "https://api.media.atlassian.com/file/" + media_id(number) + "/binary?token=redacted-in-tests")

    def mutate(self, method, path, body):
        # The response deliberately drops or withholds the ID in uncertainty scenarios.
        ledger = (self.root / ".codex/run/fixture.audit").read_text()
        if self.mode.startswith("questions-") or (self.mode.startswith("report-") and "top-level question comment intent" in ledger):
            assert method == "POST" and path == ISSUE_PATH + "/comment"
            assert "top-level question comment intent; no automatic retry" in ledger
            document = json.loads(body)
            assert set(document) == {"body"}
            assert all(node["type"] == "paragraph" for node in document["body"]["content"])
            assert "cr-comment:actor=" not in json.dumps(document)
            saved = {**stored_comment(document["body"]), "id": "18"}
            save(self.root / "comments", [*read(self.root / "comments"), saved])
            if self.mode == "questions-lost":
                raise TimeoutError
            return Response(201, saved, URL + "?focusedCommentId=18")
        assert "publication reserved;" in ledger
        if path == ISSUE_PATH + "/attachments":
            assert method == "POST" and "upload intent; no automatic retry" in ledger
            attachments = read(self.root / "attachments")
            number = str(40 + len(attachments))
            name = re.search(br'filename="([^"]+)"', body)[1].decode()
            png = body.split(b"\r\n\r\n", 1)[1].rsplit(b"\r\n--", 1)[0]
            item = {"id": number, "filename": name, "size": len(png), "mimeType": "image/png",
                    "author": {"accountId": ACTOR}, "content": f"https://{BACKEND}/rest/api/3/attachment/content/{number}"}
            save(self.root / "attachments", [*attachments, item])
            (self.root / ("attachment-" + number)).write_bytes(png)
            if self.mode == "upload-lost":
                raise TimeoutError
            return Response(200, [item])
        assert path == ISSUE_PATH + ("/comment/17" if method == "PUT" else "/comment"), path
        assert "comment intent; no automatic retry" in ledger
        document = json.loads(body)
        assert set(document) == {"body"}
        saved = stored_comment(document["body"])
        if self.mode in ("platform", "platform-edit"):
            del saved["jsdPublic"]
        if self.mode == "mismatched-readback":
            saved["body"]["content"][0]["content"][0]["text"] = "Edited between write and confirmation."
        if self.mode.startswith("report-"):
            saved["updated"] = "2026-11-20T10:02:00.000+0000"
        prior = read(self.root / "comments") if self.mode.startswith("report-") and self.mode not in ("report-update", "report-update-round") else []
        save(self.root / "comments", [*prior, saved])
        if self.mode == "create-lost":
            raise TimeoutError
        if self.mode == "edit-lost":
            return Response(502, {"private-error": "unexpected internal response"})
        return Response(200 if method == "PUT" else 201, saved, URL + "?focusedCommentId=17")

    def getresponse(self):
        return self.reply

    def close(self):
        pass


def media_id(number):
    return "12345678-9012-3456-7890-" + number.zfill(12)


def fake_github(args):
    root = Path(os.environ["JIRA_TEST_ROOT"])
    mode = os.environ["JIRA_TEST_MODE"]
    if args[:2] == ["pr", "view"]:
        assert args[2] == PULL
        previous = root / "heads"
        head = BASE if mode == "head-moved" and previous.exists() else HEAD
        previous.touch()
        title = "Save deliveries" if mode in REPORT_LINK_MODES else f"{KEY} Save deliveries"
        print(json.dumps({"url": PULL, "headRefOid": head, "isCrossRepository": False, "title": title}))
        return
    assert args[:3] == ["api", "--hostname", "github.com"] and "-X" not in args, args
    endpoint = next(a for a in args[1:] if a.startswith("repos/example/project"))
    if endpoint == "repos/example/project" and args[-2:] == ["--jq", "if .permissions.push == true then .full_name else empty end"]:
        print("example/project")
    elif "/reviews?" in endpoint:
        review = read(root / "review")
        previous = root / "reviews"
        count = int(previous.read_text()) if previous.exists() else 0
        if (mode == "review-moved" and count > 0) or (mode == "review-before-comment" and count >= 4):
            review["id"] += 1
        previous.write_text(str(count + 1))
        print(json.dumps([[review]]))
    elif "/comments?" in endpoint:
        print(json.dumps([[read(root / "legacy-review")]] if mode == "legacy-review" else [[]]))
    elif "/compare/" in endpoint:
        print('{"status":"ahead"}')
    elif "/contents/" in endpoint:
        path = endpoint.split("/contents/")[1].split("?")[0]
        image = Path(read(root / "assets")[path]).read_bytes()
        if "Accept: application/vnd.github.raw+json" in args:
            # gh 2.107 cannot transform a binary body of this media type: it exits 1 with no bytes.
            print("transform: short source buffer", file=sys.stderr)
            sys.exit(1)
        if "Accept: application/vnd.github.raw" in args:
            sys.stdout.buffer.write(image)
        elif "--jq" in args:
            print(len(image))
        else:
            print(json.dumps({"type": "file", "size": len(image)}))
    elif "/branches/" in endpoint:
        assert endpoint.endswith("/release")
        print(BASE)
    else:
        assert endpoint == "repos/example/project"
        print("release")


def fake_python(script, args):
    if Path(script).name != "jira_comment_api.py":
        os.execv(sys.executable, [sys.executable, "-B", script, *args])
    http.client.HTTPSConnection = Connection
    if os.environ["JIRA_TEST_MODE"] in ("sync", "sync-edit"):
        def unsynced(fd):
            raise OSError("fixture fsync failed")
        os.fsync = unsynced
    sys.argv = [script, *args]
    sys.path.insert(0, str(SCRIPTS))
    runpy.run_path(script, run_name="__main__")


def wiki(save_word="Save", send_word="Send", send_area="Send form · BASE → HEAD"):
    links = [f"[See in code →|{PULL}/files#diff-{digest(name.encode())}R{line}]" for name, line in
             (("src/Save.php", 2), ("src/Send.php", 3))]
    rows = [("Save", save_word, "a complete delivery", "It should appear on the list."),
                ("Send", send_word, "the delivery", "Its status should change.")]
    steps = "\n".join(f"""# {{color:#946f00}}*⚠️ {word} {thing}.*{{color}} {{color:#946f00}}(locally: yes){{color}}
  *Prerequisite:* An account with one open delivery.
  *Steps:* {word} {thing} from the delivery screen.
  *Expected result:* {result}
  *Test result:* the interactive test did not run, so the step is not verified.""" for _, word, thing, result in rows)
    return f"""Saving and sending deliveries fail. The change cannot be deployed yet.

{{expand:⚠️ Acceptance criteria}}
I checked the change on the reviewed revision and ran the delivery scenarios. Both steps failed.
* Staff can save and send a delivery. Both steps failed.
{{expand}}
{{expand:⚠️ Findings from the code review}}
You can go through the whole change here: [code of the change on GitHub|{PULL}/files]
* 🔴 {{color:#ae2e24}}*(bug):*{{color}} (Save form · HEAD) Saving a delivery fails. {links[0]}
  *How to fix:* keep the completed fields and let staff save again.
  *Fix in this ticket:* the fix is quick and I do not propose a follow-up task.
* 🔴 {{color:#ae2e24}}*(bug):*{{color}} {f"({send_area}) " if send_area else ""}Sending a delivery is a regression against the default branch. {links[1]}
  *How to fix:* keep the previous way to send it.
  *Fix in this ticket:* the fix is quick and I do not propose a follow-up task.
{{expand}}
{{expand:⚠️ Test scenarios}}
This is for the tester and for the interactive testing agent. Each scenario carries the result of its interactive test.
{steps}
{{expand}}
{{expand:What changed and what it affects}}
* {save_word} and {send_word} are available on the delivery screen.
{{expand}}
{{expand:Technical marker for AI agents}}
{{agent-marker}}
{{expand}}
""".encode()


SENTENCES = {("Save", "head"): ("Uložení selhalo.", "The save failed."),
             ("Send", "base"): ("Zásilka přešla do stavu Odesláno.", "The delivery moved to Sent."),
             ("Send", "head"): ("Odeslání selhalo.", "The dispatch failed.")}
PREFIX = {("Save", "head"): "HEAD", ("Send", "base"): "Before the change (BASE)", ("Send", "head"): "After the change (HEAD)"}


def build_review(root, captured, legacy, *, include_baseline=True, tweak=None):
    report = f"""# Code Review

**Status:** needs-fix
**Counts:** Critical 2 · Moderate 0
**Reviewed revision:** {HEAD}
**Reviewed diff fingerprint:** 1234567890abcdef
**Last updated:** 2026-11-20T10:00:00Z

---

## Technical Review

## Findings

"""
    for number, step in enumerate(("Save", "Send"), 1):
        report += f"""### 🔴 Critical {number}. {step} delivery fails

- **Location:** `src/{step}.php:{number + 1}`
- **Rule:** observable behaviour
- **Provenance:** `regression — introduced in this revision`
- **Impact:** Staff cannot complete the delivery.
- **Faulty Example:** The completed fields disappear after the action.
- **Expected behavior:** Staff can complete the action.
- **Evidence:** The {step} scenario reproduced the failure on desktop at the reviewed revision.
- **Test hint:** Check the delivery screen.
- **Suggested fix:** Preserve the previous action.

"""
    report += """## Interactive testing

| Step | Viewport | Result | Details |
| Save | desktop | Failed | The delivery was not saved. |
| Send | desktop | Failed | The delivery was not sent. |
"""
    report_path = root / "report.md"
    report_path.write_text(report)
    records = subprocess.check_output([str(Path.home() / ".local/bin/ai-review-engine"), "extract-findings", "--round", "--repo", "example/project",
                                       "--pr", "7", "--input", str(report_path)])
    findings = {Path(record["file"]).stem: record["finding_id"] for record in map(json.loads, records.splitlines())}
    manifest, evidence, assets, images = [], [], {}, []
    artifact = root / ".codex/run/fixture.artifacts"
    artifact.mkdir()
    for index, (step, state) in enumerate((("Save", "head"), ("Send", "head"), ("Send", "base"))):
        def chunk(name, data):
            return struct.pack(">I", len(data)) + name + data + struct.pack(">I", zlib.crc32(name + data))
        raw = root / "raw.png"
        raw.write_bytes(b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 2, 1, 8, 2, 0, 0, 0))
                        + chunk(b"IDAT", zlib.compress(bytes([0, index, 100, 225, 24, 56, 78]))) + chunk(b"IEND", b""))
        image = artifact / f"{step.lower()}-{state}.png"
        subprocess.run([str(Path.home() / ".local/bin/ai-agent-policy"), "sanitize-png", str(raw), str(image)], capture_output=True, check=True)
        fid = findings[step]
        entry = dict(file=str(image), finding_id=fid, finding_type="bug", state=state, do_not_file_publicly=False)
        observed, observed_review = SENTENCES[(step, state)]
        manifest_observed = "Uložení nešlo." if (tweak, step, state) == ("sentence-mismatch", "Save", "head") else observed
        capture_review = "Dispatch *failed*." if (tweak, step, state) == ("bad-sentence", "Send", "head") else observed_review
        evidence.append(dict(entry, step=step, viewport="desktop", kind="ui", verdict="passed" if state == "base" else "failed",
                             own_pixels=True, visually_verified=True, secret_free=True, regression=step == "Send",
                             observed=observed, observed_review=capture_review,
                             revision=BASE if state == "base" else HEAD, sha256=digest(image.read_bytes())))
        manifest.append(dict(entry, crop="page", masking="none", masked_in_capture_session=False, not_error_page=True,
                             own_data_only=True, default_branch="release" if state == "base" else None,
                             observed=manifest_observed, observed_review=observed_review))
        key = f"pr-7/{HEAD[:12]}-{fid}-{state}.png"
        assets[key] = str(image)
        caption = f"{PREFIX[(step, state)]} – {observed_review}"
        images.append(f"**{caption}**\n![{caption}](https://github.com/example/project/blob/{ASSET}/{key}?raw=true)")
    run = root / ".codex/run"
    save(root / "assets", assets)
    save(run / "fixture.screenshots.json", [entry for entry in manifest if include_baseline or entry["state"] != "base"] if captured else [])
    save(run / "fixture.screenshot-evidence.json", {"jira_source": URL, "target": PULL, "reviewed_head": HEAD, "captures": evidence})
    encoded = report.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;").rstrip()
    body = "\n".join([*images, "<!-- cr-review-meta", encoded, "-->", "<!-- cr-comment:actor=qa -->"])
    save(root / "review", {"id": 9, "body": body, "state": "CHANGES_REQUESTED", "commit_id": HEAD,
                          "submitted_at": "2026-11-20T10:00:00Z", "user": {"login": "qa"}, "author_association": "MEMBER"})
    if legacy:
        body = "\n".join([report, *images, "<!-- cr-comment:actor=qa -->"])
        save(root / "legacy-review", {"id": 10, "body": body, "created_at": "2026-11-21T10:00:00Z",
                                      "user": {"login": "qa"}, "author_association": "MEMBER"})
    return digest(body.encode())


def launch(root, mode, command, entry="upsert-comment.sh"):
    program = [sys.executable, "-B"] if entry.endswith(".py") else []
    return subprocess.run([*program, str(SCRIPTS / entry), *command], cwd=root, capture_output=True, text=True,
                          timeout=75, env={**os.environ, "PATH": str(root / "bin") + os.pathsep + os.environ["PATH"],
                                           "JIRA_TEST_ROOT": str(root), "JIRA_TEST_MODE": mode, "TEST_PYTHON": sys.executable,
                                           "TEST_ENTRY": str(Path(__file__).resolve()), "ACLI_CONFIG_DIR": str(root / "profile"),
                                           "JIRA_API_EMAIL": "qa@example.test", "JIRA_API_TOKEN": "fixture-token",
                                           "AUDIT_TRAIL_FILE": str(root / ".codex/run/fixture.audit"), "AUDIT_TRAIL_ROLE": "april"})


def scenario(mode, receipt=None):
    with (tempfile.TemporaryDirectory(prefix="jira-publication-") if receipt is None else nullcontext(receipt)) as temp:
        root = Path(temp).resolve()
        run = root / ".codex/run"
        run.mkdir(parents=True)
        bin_dir = root / "bin"
        bin_dir.mkdir()
        (run / "fixture.audit").touch(mode=0o600)
        subprocess.run(["git", "init", "--quiet"], cwd=root, check=True)
        subprocess.run(["git", "remote", "add", "origin", "https://github.com/example/project.git"], cwd=root, check=True)
        scripts = {
            "python3": 'if [[ "$1" == -B ]]; then shift; fi\nexec "$TEST_PYTHON" -B "$TEST_ENTRY" --python "$@"\n',
            "gh": 'exec "$TEST_PYTHON" -B "$TEST_ENTRY" --gh "$@"\n',
            "acli": '''[[ "$ACLI_CONFIG_DIR" == "$JIRA_TEST_ROOT/profile" ]] || exit 91
case "$1 $2 $3" in
  'jira auth status') printf 'Site: example.atlassian.net\nEmail: qa@example.test\n' ;;
  'jira workitem search') echo '[{"fields":{"assignee":{"accountId":"qa"}}}]' ;;
  'jira workitem view') echo '{"fields":{"comment":{"startAt":0,"total":0,"comments":[]}}}' ;;
  *) echo 'legacy mutation unexpectedly attempted' >&2; exit 92 ;;
esac
''',
        }
        for name, source in scripts.items():
            path = bin_dir / name
            path.write_text("#!/usr/bin/env bash\n" + source)
            path.chmod(0o700)
        save(root / "comments", [])
        save(root / "attachments", [])
        (root / "calls").touch()
        source = root / "summary.wiki"
        source.write_bytes(wiki("Store", "Release", {"no-area": None, "wrong-area": "Send form · HEAD"}.get(mode, "Send form · BASE → HEAD")))
        manifest = run / "fixture.screenshots.json"
        context = run / "fixture.jira-publication.json"
        if mode.startswith("report-"):
            editing_report = mode == "report-update"
            later_round = mode == "report-update-round"
            editing_report = editing_report or later_round
            old_wiki = wiki().replace(b"{agent-marker}", ("_cr-comment:actor=" + digest(b"qa@example.test")[:16] + "_").encode())
            if editing_report:
                old_wiki = old_wiki.replace(b"\n\n{expand:", ("\n\nReviewed revision: " + (BASE if later_round else HEAD) + "\n\n{expand:").encode(), 1)
            if later_round:
                question = b"* \xe2\x84\xb9\xef\xb8\x8f *(question):* [~accountid:owner] Should staff retain access?\n"
                old_wiki = old_wiki.replace(b"* Staff can save and send a delivery. Both steps failed.\n",
                                            b"* Staff can save and send a delivery. Both steps failed.\n" + question)
            old_adf = subprocess.run([str(Path.home() / ".local/bin/ai-team"), "wiki-to-adf"], input=old_wiki,
                                     capture_output=True, check=True).stdout
            old = {**stored_comment(json.loads(old_adf)), "id": "17" if editing_report else "16",
                   "updated": "2026-11-20T10:01:00.000+0000"}
            existing = [old]
            if mode in REPORT_LINK_MODES and mode != "report-link-description":
                url = "https://github.com/example/other/pull/7" if mode in ("report-link-other", "report-link-label") else PULL
                if mode == "report-link-comment":
                    url += "/files#diff-1"
                node = {"type": "inlineCard", "attrs": {"url": url}}
                if mode in ("report-link-label", "report-link-removed"):
                    node = {"type": "text", "text": PULL, "marks": [{"type": "link", "attrs": {"href": url}}]}
                if mode == "report-link-path":
                    node = {"type": "inlineCard", "attrs": {"url": PULL + "/../8"}}
                if mode == "report-link-text-path":
                    node = {"type": "text", "text": "Pull request: " + PULL + "/../8"}
                existing.append({**stored_comment(pr_link_adf(node)), "id": "15"})
            save(root / "comments", existing)
            source.write_bytes(wiki().replace(b"The change cannot be deployed yet.",
                b"The change cannot be deployed yet. [~accountid:owner] I added the product question in a separate comment."))
            if later_round:
                source.write_bytes(source.read_bytes()
                    .replace(b"Saving and sending deliveries fail. The change cannot be deployed yet.",
                        b"[~accountid:owner] please decide the product question. [~accountid:qa] please check the technical question. The change cannot be deployed yet.")
                    .replace(b"* Staff can save and send a delivery. Both steps failed.\n",
                        b"* Staff can save and send a delivery. Both steps failed.\n"
                        b"* \xe2\x84\xb9\xef\xb8\x8f *(question):* [~accountid:owner] Should staff retain access?\n"
                        b"* \xe2\x84\xb9\xef\xb8\x8f *(question):* [~accountid:qa] Does the technical retry preserve the previous behavior?\n"
                        b"  *What the documentation says:* [Retry guide|https://docs.example.test/retries#preserve]\n"))
            questions = root / "questions.wiki"
            questions.write_text("[~accountid:owner] Should we keep the current approval rule?\n")
            snapshot = root / "new-report.json"
            approved = root / "approved-review.json"
            identity = {"actor": ACTOR, "issue": URL, "issue_id": ISSUE}
            if editing_report:
                identity.update(comment_id="17", previous_updated=old["updated"])
            save(snapshot, identity)
            save(approved, dict(report_mode="update" if editing_report else "new", repository="example/project", pull_requests=["7"], revision=HEAD,
                                criteria="present", review_author=ACTOR if later_round else "none", product_owner="owner", review_pr=PULL,
                                review_home="review", review_id="9", review_body_sha256=build_review(root, captured=False, legacy=False),
                                questions_sha256=digest(source.read_bytes()) if later_round else digest(questions.read_bytes()),
                                **({"documentation_links": ["https://docs.example.test/retries#preserve"]} if later_round else {})))
            prepare = "--prepare-edit" if editing_report else "--prepare-create"
            prepared = launch(root, mode, [prepare, str(snapshot), str(source), str(approved)], "jira_comment_api.py")
            assert prepared.returncode == 0, prepared.stderr
            publish = ["--operator-edit", "--comment-id", "17"] if editing_report else ["--create", "--operator-create"]
            result = launch(root, mode, ["--summary", *publish, KEY, str(source)])
            if mode in ("report-link-other", "report-link-label", "report-link-path", "report-link-text-path", "report-link-removed"):
                assert result.returncode == 3 and "review" in result.stderr, result.stderr
                assert all(call.startswith("GET ") for call in (root / "calls").read_text().splitlines())
                if mode == "report-link-removed":
                    assert (root / "reviews").exists()
                return
            assert result.returncode == 0 and result.stdout.strip() == URL + "?focusedCommentId=17", result.stderr
            results = read(root / "comments")
            main_report = results[-1]
            assert (editing_report or results[0] == old) and " head=" + HEAD in json.dumps(main_report["body"])
            if later_round:
                assert "Should staff retain access?" in json.dumps(main_report["body"])
                assert "Does the technical retry preserve the previous behavior?" in json.dumps(main_report["body"])
                calls = (root / "calls").read_text().splitlines()
                assert calls.count("POST " + ISSUE_PATH + "/comment") == 0
                assert calls.count("PUT " + ISSUE_PATH + "/comment/17") == 1
                # The verified operation is finished, so the next one replaces its context. A second one that nothing
                # verified keeps the context and the refusal names the file and the operation.
                save(snapshot, {**identity, "previous_updated": main_report["updated"]})
                renewed = launch(root, mode, ["--prepare-edit", str(snapshot), str(source), str(approved)], "jira_comment_api.py")
                assert renewed.returncode == 0 and read(context)["previous_updated"] == main_report["updated"], renewed.stderr
                save(snapshot, {**identity, "previous_updated": "2026-11-20T10:09:00.000+0000"})
                refused = launch(root, mode, ["--prepare-edit", str(snapshot), str(source), str(approved)], "jira_comment_api.py")
                assert refused.returncode == 3 and "fixture.jira-publication.json names another operation" in refused.stderr, refused.stderr
                assert "does not show as verified" in refused.stderr and "/edit/17/" + main_report["updated"] in refused.stderr
                assert read(context)["previous_updated"] == main_report["updated"]
                return
            result = launch(root, mode, ["--create", "--questions-only", main_report["updated"], KEY, str(questions)])
            assert result.returncode == 0 and result.stdout.strip() == URL + "?focusedCommentId=18", result.stderr
            calls = (root / "calls").read_text().splitlines()
            assert calls.count("POST " + ISSUE_PATH + "/comment") == (1 if editing_report else 2)
            assert calls.count("PUT " + ISSUE_PATH + "/comment/17") == int(editing_report)
            assert editing_report or read(root / "comments")[0] == old
            return
        if mode.startswith("questions-"):
            updated = "2026-11-20T10:02:00.000+0000"
            marker = ("_cr-comment:actor=" + digest(b"qa@example.test")[:16] + "_").encode()
            report_wiki = wiki().replace(b"{agent-marker}", marker)
            converted = subprocess.run([str(Path.home() / ".local/bin/ai-team"), "wiki-to-adf"], input=report_wiki,
                                       capture_output=True, check=True).stdout
            old = {**stored_comment(json.loads(converted)), "updated": updated}
            save(root / "comments", [old])
            questions = root / "questions.wiki"
            questions.write_text("[~accountid:owner] Only staff can submit the form. I suggest keeping that rule. Do you agree?\n")
            if mode == "questions-invalid":
                questions.write_text(questions.read_text() + "\nSee the pull request.\n")
            snapshot = root / "review-snapshot.json"
            approved = root / "approved-review.json"
            save(snapshot, dict(actor=ACTOR, issue=URL, issue_id=ISSUE, comment_id="17",
                                previous_updated="2026-11-20T10:01:00.000+0000"))
            save(approved, dict(repository="example/project", pull_requests=["7"], revision=HEAD, criteria="present",
                                review_author="none", product_owner="owner", questions_sha256=digest(questions.read_bytes())))
            prepared = launch(root, mode, ["--prepare-edit", str(snapshot), str(source), str(approved)], "jira_comment_api.py")
            assert prepared.returncode == 0 and prepared.stdout.strip() == str(context), prepared.stderr
            plan = read(context)
            command = ["--create", "--questions-only",
                       updated if mode != "questions-stale" else "2026-11-20T10:03:00.000+0000", URL, str(questions)]
            first = launch(root, mode, command)
            if mode in ("questions-stale", "questions-invalid"):
                assert first.returncode == 3 and read(root / "comments") == [old]
                assert "POST " not in (root / "calls").read_text()
                return
            assert first.returncode == (3 if mode == "questions-lost" else 0), first.stderr
            second = launch(root, mode, command)
            assert second.returncode == 0 and second.stdout.strip() == URL + "?focusedCommentId=18", second.stderr
            assert "action=recovered id=18" in second.stderr
            questions.write_text(questions.read_text().replace("staff", "admins"))
            save(context, {**plan, "questions_sha256": digest(questions.read_bytes())})
            changed_draft = launch(root, mode, command)
            assert changed_draft.returncode == 3 and "questions-snapshot" in changed_draft.stderr, changed_draft.stderr
            assert (root / "calls").read_text().splitlines().count("POST " + ISSUE_PATH + "/comment") == 1
            states = list(run.glob("fixture.questions-*.json"))
            assert len(states) == 1 and read(states[0])["comment"] == "18"
            assert read(root / "comments")[0] == old
            return
        editing = mode in ("edit", "legacy-byline", "edit-lost", "mismatched-readback", "target", "actor", "issue",
                           "previous", "foreign-comment", "visibility", "no-context", "wiki-change", "manual",
                           "platform-edit", "jsm-unknown", "unknown-project", "sync-edit", "rest-edit", "rest-edit-stale",
                           "edit-answers", "edit-dropped-question", "edit-discussed-question", "edit-discussed-unlinked", "edit-discussed-no-evidence", "rest-edit-unchanged",
                           "rest-edit-with-media", "rest-edit-with-inline-media", "rest-edit-add-media", "rest-edit-protect-media", "rest-edit-no-capture")
        plan = dict(mode="operator-edit" if editing else "create", actor=ACTOR, issue=URL, issue_id=ISSUE,
                    criteria="present", review_author="none", repository="example/project", revision=HEAD,
                    pull_requests=["7"], wiki_sha256=digest(source.read_bytes()))
        if editing:
            marker = "_cr-comment:actor=" + digest(b"qa@example.test")[:16] + "_"
            old_wiki = b"Manual note from the operator." if mode == "manual" else wiki().replace(b"{agent-marker}", marker.encode())
            question = b"* [~accountid:owner] Should staff retain access? Blocks the merge.\n"
            if mode in ("edit-answers", "edit-dropped-question", "edit-discussed-question", "edit-discussed-unlinked", "edit-discussed-no-evidence"):
                opening = b"* Staff can save and send a delivery. Both steps failed.\n"
                old_wiki = old_wiki.replace(opening, opening + question, 1)
            if mode == "legacy-byline":
                old_wiki = b"AI Olympus \xc2\xb7 " + wiki().split(b"{expand:Technical marker", 1)[0]
            previous = root / "prior.json"
            converted = subprocess.run([str(Path.home() / ".local/bin/ai-team"), "wiki-to-adf"], input=old_wiki, capture_output=True, check=True).stdout
            save(previous, json.loads(converted))
            plan.update(comment_id="17", previous_sha256=digest(previous.read_bytes()))
            old = stored_comment(read(previous), "other" if mode == "foreign-comment" else ACTOR)
            if mode == "previous":
                old["body"]["content"][0]["content"][0]["text"] += " The operator edited the note."
            if mode == "visibility":
                old["jsdPublic"] = False
            if mode in ("platform-edit", "jsm-unknown"):
                del old["jsdPublic"]
            save(root / "comments", [old])
            arguments = ["--operator-edit", "--comment-id", "17", "--previous-adf", str(previous)]
            if mode == "edit-answers":
                answer = "  ✅ *Answer* (Owner, 21 Nov): Staff retain access. The code matches. This does not block the merge.\n".encode()
                source.write_bytes(source.read_bytes().replace(opening, opening + question + answer, 1))
                plan["wiki_sha256"] = digest(source.read_bytes())
            if mode in ("edit-discussed-question", "edit-discussed-unlinked", "edit-discussed-no-evidence"):
                whole = f"You can go through the whole change here: [code of the change on GitHub|{PULL}/files]\n".encode()
                link = (f"[comment of 21 Nov|{URL}?focusedCommentId=42]" if mode != "edit-discussed-unlinked"
                        else "comment of 21 Nov")
                verification = ("Verification: does not hold." if mode == "edit-discussed-no-evidence" else
                                "Verification: holds in part — staff keep access, but the audit entry is still missing. "
                                "Evidence: ran StaffAccessTest on the reviewed revision, expected: an audit entry, "
                                "actual: Failed asserting that 0 is identical to 1. "
                                f"[StaffAccessTest →|https://github.com/example/project/blob/{HEAD}/src/Save.php#L2]")
                entry = f"Discussed after the previous review: the question Should staff retain access? Blocks the merge. — {link}. {verification}\n".encode()
                source.write_bytes(source.read_bytes().replace(whole, whole + entry, 1))
                plan["wiki_sha256"] = digest(source.read_bytes())
            if mode in ("rest-edit", "rest-edit-stale", "edit-answers", "edit-dropped-question", "edit-discussed-question", "edit-discussed-unlinked", "edit-discussed-no-evidence", "rest-edit-unchanged", "rest-edit-with-media",
                        "rest-edit-with-inline-media", "rest-edit-add-media", "rest-edit-protect-media", "rest-edit-no-capture"):
                plan.pop("previous_sha256")
                plan["previous_updated"] = "2026-11-20T10:01:00.000+0000"
                old["updated"] = "2026-11-20T10:02:00.000+0000" if mode == "rest-edit-stale" else plan["previous_updated"]
                if mode == "rest-edit-unchanged":
                    source.write_bytes(wiki())
                    plan["wiki_sha256"] = digest(source.read_bytes())
                else:
                    old["body"]["content"][0]["content"][0]["text"] += " Manually edited in Jira."
                if mode in ("rest-edit-with-media", "rest-edit-protect-media", "rest-edit-no-capture"):
                    media = {"type": "media", "attrs": {"id": media_id("1")}}
                    old["body"]["content"].insert(-1, {"type": "mediaSingle", "content": [media]})
                if mode == "rest-edit-with-inline-media":
                    media = {"type": "mediaInline", "attrs": {"id": media_id("1")}}
                    old["body"]["content"][0]["content"].append(media)
                save(root / "comments", [old])
                arguments = ["--operator-edit", "--comment-id", "17"]
        else:
            legacy = mode == "legacy-review"
            review_sha = build_review(root, captured=mode not in ("create-lost", "text", "concurrent"),
                                      legacy=legacy, include_baseline=mode != "no-base", tweak=mode)
            proof = run / "fixture.screenshot-evidence.json"
            plan.update(review_pr=PULL, review_id="10" if legacy else "9", qa_sha256=digest(proof.read_bytes()),
                        review_home="comment" if legacy else "review", review_body_sha256=review_sha)
            if mode == "qa-flip":
                changed = read(proof)
                capture = changed["captures"][0]
                image = Path(capture["file"])
                image.write_bytes(Path(changed["captures"][1]["file"]).read_bytes())
                capture["sha256"] = digest(image.read_bytes())
                save(proof, changed)
            arguments = ["--create", "--screenshots", str(manifest), "--slug", "fixture"]
        if mode in ("rest-edit-add-media", "rest-edit-protect-media", "rest-edit-no-capture"):
            review_sha = build_review(root, captured=mode != "rest-edit-no-capture", legacy=False)
            proof = run / "fixture.screenshot-evidence.json"
            plan.update(review_pr=PULL, review_id="9", qa_sha256=digest(proof.read_bytes()), review_home="review", review_body_sha256=review_sha)
            arguments += ["--screenshots", str(manifest), "--slug", "fixture"]
        if mode != "no-context":
            save(context, plan)
        if mode == "wiki-change":
            source.write_bytes(wiki("Save", "Release"))
        target = "https://other-example.atlassian.net/browse/TEST-1" if mode == "target" else KEY
        command = ["--summary", *arguments, target, str(source)]
        if mode == "concurrent":
            with ThreadPoolExecutor(max_workers=2) as pool:
                futures = [pool.submit(launch, root, mode, command) for _ in range(2)]
                first, second = sorted((future.result() for future in futures), key=lambda p: p.returncode)
            assert second.returncode == 3 and "prior-attempt" in second.stderr
            result = first
        else:
            result = launch(root, mode, command)
        calls = (root / "calls").read_text().splitlines()
        mutations = [call for call in calls if not call.startswith("GET ")]

        if receipt is not None:
            save(root / "result.json", {"exit": result.returncode, "stdout": result.stdout, "stderr": result.stderr, "requests": calls})
        if mode == "rest-edit-unchanged":
            assert result.returncode == 0 and "action=unchanged id=17" in result.stderr, result.stderr
            assert mutations == [] and read(root / "comments")[0] == old
        elif mode in ("edit-dropped-question", "edit-discussed-unlinked"):
            assert result.returncode == 3 and "prior questions must keep their exact text" in result.stderr, result.stderr
            assert mutations == [] and read(root / "comments")[0] == old
        elif mode == "edit-discussed-no-evidence":
            assert result.returncode == 3 and "discussed entries" in result.stderr, result.stderr
            assert mutations == [] and read(root / "comments")[0] == old
        elif mode in ("rest-edit-with-media", "rest-edit-with-inline-media", "rest-edit-no-capture"):
            assert result.returncode == 3 and "previous-comment media must be preserved" in result.stderr, result.stderr
            assert mutations == [] and read(root / "comments")[0] == old
        elif mode in ("edit", "edit-lost", "rest-edit", "rest-edit-add-media", "rest-edit-protect-media", "edit-answers", "edit-discussed-question", "media", "legacy-review", "text", "concurrent",
                    "platform", "platform-edit", "qa-flip", "no-base", "late-base",
                    "no-area", "wrong-area", "bad-sentence", "sentence-mismatch"):
            assert result.returncode == 0, (mode, result.stderr, calls)
            assert result.stdout.strip() == URL + "?focusedCommentId=17"
            body = read(root / "comments")[0]["body"]
            if editing and mode not in ("rest-edit-add-media", "rest-edit-protect-media"):
                assert mutations == ["PUT " + ISSUE_PATH + "/comment/17"]
                assert "Store a complete delivery" in json.dumps(body) and "Store and Release are available" in json.dumps(body)
                assert sum(call == "GET " + ISSUE_PATH + "/comment/17" for call in calls) == 3
                if mode == "edit-discussed-question":
                    discussed_adf = json.dumps(body, ensure_ascii=False)
                    assert "Discussed after the previous review: the question Should staff retain access?" in discussed_adf
                    assert URL + "?focusedCommentId=42" in discussed_adf
                    assert "actual: Failed asserting that 0 is identical to 1." in discussed_adf
                    assert "https://github.com/example/project/blob/" + HEAD + "/src/Save.php#L2" in discussed_adf
                if mode == "edit-answers":
                    answer_adf = json.dumps(body)
                    assert "Should staff retain access? Blocks the merge." in answer_adf and "The code matches." in answer_adf
            elif mode in ("media", "legacy-review", "platform", "rest-edit-add-media", "rest-edit-protect-media"):
                if mode == "rest-edit-protect-media":
                    assert media_id("1") not in json.dumps(body), "the replaced media stays in the edited comment"
                publish_call = "PUT " + ISSUE_PATH + "/comment/17" if editing else "POST " + ISSUE_PATH + "/comment"
                assert mutations == ["POST " + ISSUE_PATH + "/attachments"] * 3 + [publish_call]
                findings = next(n for n in body["content"] if n.get("attrs", {}).get("title") == "❌ Findings from the code review")
                first, second = [item["content"] for item in findings["content"][1]["content"]]
                for item, ids, captions in ((first, ["41"], ["HEAD – Uložení selhalo."]),
                                            (second, ["40", "42"], ["Before the change (BASE) – Zásilka přešla do stavu Odesláno.",
                                                                    "After the change (HEAD) – Odeslání selhalo."])):
                    assert len(item) == 4 + len(ids) * 2 and item[-2]["content"][0]["text"] == "Fix: "
                    assert item[0]["content"][0]["text"].startswith("❌ Saving" if item is first else "❌ Sending")
                    assert item[0]["content"][1]["text"] == " (bug)"
                    for index, (number, caption) in enumerate(zip(ids, captions), 1):
                        assert item[2 * index]["content"] == [{"type": "text", "text": caption, "marks": [{"type": "strong"}]}]
                        node = item[2 * index + 1]["content"][0]
                        assert item[2 * index + 1]["attrs"] == {"layout": "align-start"}
                        assert node["type"] == "media" and node["attrs"]["id"] == media_id(number) and node["attrs"]["alt"] == caption
                        assert node["attrs"]["type"] == "file" and node["attrs"]["collection"] == ""
            elif mode in ("no-area", "wrong-area", "bad-sentence"):
                findings = next(n for n in body["content"] if n.get("attrs", {}).get("title") == "❌ Findings from the code review")
                first, second = [item["content"] for item in findings["content"][1]["content"]]
                reason = {"no-area": "does not name its area and versions", "wrong-area": "do not match the captures",
                          "bad-sentence": "state sentence"}[mode]
                assert len(first) == 6 and len(second) == 4 and reason in result.stderr and "text only" in result.stderr, result.stderr
                assert mutations == ["POST " + ISSUE_PATH + "/attachments", "POST " + ISSUE_PATH + "/comment"]
            elif mode == "sentence-mismatch":
                findings = next(n for n in body["content"] if n.get("attrs", {}).get("title") == "❌ Findings from the code review")
                first, second = [item["content"] for item in findings["content"][1]["content"]]
                assert len(first) == 4 and len(second) == 8 and "the state sentence of the manifest differs from the independent capture" in result.stderr
                assert mutations == ["POST " + ISSUE_PATH + "/attachments"] * 2 + ["POST " + ISSUE_PATH + "/comment"]
            elif mode in ("no-base", "late-base"):
                findings = next(n for n in body["content"] if n.get("attrs", {}).get("title") == "❌ Findings from the code review")
                first, second = [item["content"] for item in findings["content"][1]["content"]]
                assert len(first) == 6 and len(second) == 4 and "text only" in result.stderr
                assert mutations == ["POST " + ISSUE_PATH + "/attachments"] * (3 if mode == "late-base" else 1) + ["POST " + ISSUE_PATH + "/comment"]
            else:
                assert mutations == ["POST " + ISSUE_PATH + "/comment"]
                assert "no eligible verified images" in result.stderr and "mediaSingle" not in json.dumps(body)
            assert "publication verified (exit 0)" in (run / "fixture.audit").read_text()
        elif mode in ("create-lost", "upload-lost"):
            assert result.returncode == 3 and len(mutations) == 1, (mode, result.stderr, calls)
            manifest.unlink()
            source.write_bytes(wiki("Save", "Release"))
            save(context, dict(plan, wiki_sha256=digest(source.read_bytes()), review_id="10"))
            second = launch(root, mode, command)
            assert second.returncode == 3 and "prior-attempt" in second.stderr
            context.unlink()
            legacy = launch(root, mode, ["--summary", "--create", KEY, str(source)])
            assert legacy.returncode == 3 and "reconciliation" in legacy.stderr
            assert (root / "calls").read_text().splitlines() == calls
        else:
            stages = {"legacy-byline": "previous-comment", "target": "destination", "actor": "identity", "issue": "issue", "previous": "previous-comment",
                      "foreign-comment": "previous-comment", "review-before-comment": "review",
                      "visibility": "previous-comment", "no-context": "publication-context", "wiki-change": "approved-wiki",
                      "manual": "previous-comment", "partial": "comment-snapshot", "head-moved": "review", "review-moved": "review",
                      "sync": "media", "mismatched-readback": "readback-body id=17", "sync-edit": "comment-intent",
                      "unknown-project": "issue", "jsm-unknown": "previous-comment", "rest-edit-stale": "readback-body"}
            assert result.returncode == 3 and stages[mode] in result.stderr, (mode, result.stderr, calls)
            expected = {"mismatched-readback": ["PUT " + ISSUE_PATH + "/comment/17"],
                        "review-before-comment": ["POST " + ISSUE_PATH + "/attachments"] * 3}
            assert mutations == expected.get(mode, [])
        assert all(value not in result.stderr for value in ("fixture-token", "internal response", "AI Olympus"))


if __name__ == "__main__":
    if sys.argv[1] == "--gh":
        fake_github(sys.argv[2:])
    elif sys.argv[1] == "--python":
        fake_python(sys.argv[2], sys.argv[3:])
    else:
        scenario(sys.argv[1], sys.argv[2] if len(sys.argv) == 3 else None)
