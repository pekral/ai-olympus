#!/usr/bin/env python3
"""Select the tracker write using only authenticated loader snapshots."""

import argparse
import json
import re
import subprocess
from datetime import datetime
from pathlib import Path


OID = re.compile(r"(?:[a-f0-9]{40}|[a-f0-9]{64})")
AGENT_MARKER = re.compile(r"[a-z][a-z0-9-]*:actor=")
REVISION_MARKER = re.compile(r"<!-- cr-report-head:([a-f0-9]+) -->")
REVISION_HEADER = re.compile(r"(?m)^(?:\*\*Reviewed revision:\*\*|Reviewed revision:) ([a-f0-9]+)$")


def timestamp(value):
    if not isinstance(value, str) or "T" not in value:
        raise ValueError("missing timestamp")
    parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if parsed.utcoffset() is None:
        raise ValueError("timezone missing")
    return parsed


def report_revision(body, marker):
    jira_revision = re.compile(r"(?m)^\s*_?cr-comment:actor=" + re.escape(marker)
                               + r"(?: lines=[a-f0-9,]+)? head=([a-f0-9]+)_?\s*$")
    revisions = set(REVISION_MARKER.findall(body) + REVISION_HEADER.findall(body) + jira_revision.findall(body))
    if len(revisions) == 1:
        revision = next(iter(revisions))
        if OID.fullmatch(revision):
            return revision
    return None


def identity(value):
    if isinstance(value, (str, int)) and not isinstance(value, bool) and re.fullmatch(r"[1-9][0-9]*", str(value)):
        return str(value)
    raise ValueError("comment ID missing")


def trusted_reports(comments, args):
    query = '''include "review-trust";
      map(select(if $tracker == "jira" then trusted_jira_report($actor; $marker)
                 else .author == $actor and trusted_review end))'''
    result = subprocess.run(["jq", "-L", args.trust_dir, "--arg", "tracker", args.tracker,
                             "--arg", "actor", args.actor, "--arg", "marker", args.marker_actor or args.actor, query],
                            input=json.dumps(comments), capture_output=True, text=True, check=True)
    return json.loads(result.stdout)


def jira_topology(source, raw):
    """Merge only parent IDs from the complete native connector pages."""
    pages = raw if isinstance(raw, list) else [raw]
    parent_ids = {}
    for index, wrapped in enumerate(pages):
        page = wrapped.get("data", wrapped)
        batch = page["comments"]
        if (page["startAt"] != len(parent_ids) or not isinstance(batch, list) or not batch
                or page["isLast"] is not (index == len(pages) - 1)
                or page["total"] < len(parent_ids) + len(batch)):
            raise ValueError("incomplete Jira thread pages")
        if index == 0:
            total = page["total"]
        if total != page["total"]:
            raise ValueError("Jira thread page count changed")
        for entry in batch:
            comment_id = identity(entry["id"])
            if comment_id in parent_ids:
                raise ValueError("duplicate Jira thread comment")
            parent_ids[comment_id] = identity(entry["parentId"]) if entry.get("parentId") is not None else None
    if not pages or len(parent_ids) != total or set(parent_ids) != {identity(c["id"]) for c in source["comments"]}:
        raise ValueError("Jira thread snapshots differ")
    return {**source, "commentParentsComplete": True,
            "comments": [{**c, "parentId": parent_ids[identity(c["id"])]} for c in source["comments"]]}


def decide(source, pr, args):
    result = {"report": "new", "reason": "no-trusted-report", "previousReportId": None, "replyIds": []}
    hold = {**result, "report": "hold", "reason": "timeline-unverified"}
    try:
        comments = source["comments"]
        if not isinstance(comments, list) or not all(isinstance(comment, dict) for comment in comments):
            return hold
        if source.get("reportTimelineComplete", source.get("commentsComplete")) is not True \
                or source.get("commentParentsComplete") is not True:
            return hold
        head = pr.get("headRefOid", "")
        if not isinstance(head, str) or not OID.fullmatch(head):
            return hold
        if pr.get("commitsComplete") is not True or not isinstance(pr.get("commits"), list):
            return hold
        commits = pr["commits"]
        if not commits or commits[-1].get("oid") != head or not all(OID.fullmatch(c.get("oid", "")) for c in commits):
            return hold
        prior = [(timestamp(c.get("createdAt", c.get("created"))), identity(c["id"]), c) for c in trusted_reports(comments, args)]
        if not prior:
            return result
        prior.sort(key=lambda item: item[0], reverse=True)
        created, report_id, report = prior[0]
        hold = {**result, "report": "hold", "reason": "timeline-unverified", "previousReportId": report_id}
        if len(prior) > 1 and prior[1][0] == created:
            return hold
        result["previousReportId"] = report_id
        stored_head = report_revision(report["body"], args.marker_actor or args.actor)
        if stored_head is None:
            return hold
        if "parentId" not in report or report["parentId"] is not None:
            return hold
        identities = [identity(c["id"]) for c in comments]
        if len(set(identities)) != len(identities):
            return hold
        # A later review stays in the same report. The publisher replaces the
        # verified revision marker only after it has re-read this exact report.
        if stored_head != head:
            return {**result, "report": "update", "reason": "head-changed"}
        if any(timestamp(c["committedDate"]) > created for c in commits):
            return {**result, "report": "update", "reason": "newer-commit"}
        replies = []
        unrelated = False
        for comment, comment_id in zip(comments, identities):
            if comment_id == report_id:
                continue
            when = timestamp(comment.get("createdAt", comment.get("created")))
            if when == created:
                return hold
            if when < created:
                continue
            parent = comment["parentId"]
            author = comment.get("authorAccountId") if args.tracker == "jira" else comment.get("author")
            body = comment["body"]
            if not isinstance(author, str) or not author or not isinstance(body, str):
                return hold
            # Receipts from the retired question-only writer remain history
            # inputs. They do not cause another report to be created.
            if parent is None and comment_id == args.questions_id and author == args.actor:
                continue
            if parent is None and not AGENT_MARKER.search(body):
                if comment.get("authorKind") not in ("human", "bot"):
                    return result
                if comment["authorKind"] == "human":
                    return {**result, "report": "update", "reason": "new-top-level-comment"}
            if parent is not None and identity(parent) == report_id:
                replies.append((when, comment_id))
            else:
                unrelated = True
        if unrelated:
            return {**result, "report": "update", "reason": "activity-outside-report-thread"}
        if not replies:
            # The caller compares the newly rendered report before writing. It
            # can therefore no-op when there is no new review content, while a
            # newly approved question still has this verified report to edit.
            return {**result, "report": "update", "reason": "no-thread-replies"}
        return {**result, "report": "update", "reason": "only-report-thread-replies",
                "replyIds": [comment_id for _, comment_id in sorted(replies)]}
    except (AttributeError, KeyError, TypeError, ValueError, OSError, subprocess.SubprocessError):
        return hold


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("trust_dir")
    parser.add_argument("--tracker", choices=("jira", "github"), required=True)
    parser.add_argument("--source-json", type=Path, required=True)
    parser.add_argument("--pr-json", type=Path, required=True)
    parser.add_argument("--actor", required=True)
    parser.add_argument("--jira-thread-json", type=Path, help="complete native Jira connector comment pages")
    parser.add_argument("--marker-actor", help="authenticated Jira marker digest")
    parser.add_argument("--questions-id", help="legacy verified standalone question receipt")
    args = parser.parse_args()
    try:
        source = json.loads(args.source_json.read_bytes())
        pr = json.loads(args.pr_json.read_bytes())
    except (OSError, ValueError):
        source = pr = {}
    if args.tracker == "jira" and args.jira_thread_json is not None:
        try:
            source = jira_topology(source, json.loads(args.jira_thread_json.read_bytes()))
        except (AttributeError, KeyError, TypeError, ValueError, OSError):
            source = {**source, "commentParentsComplete": False} if isinstance(source, dict) else {}
    print(json.dumps(decide(source, pr, args), separators=(",", ":")))


if __name__ == "__main__":
    main()
