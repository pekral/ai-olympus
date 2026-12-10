"""Render validated review evidence as the reader-facing Jira comment."""
import json
import re
import sys
from copy import deepcopy

FINDINGS = ("Findings from the code review", "Nálezy z kontroly kódu")
CRITERIA = ("Acceptance criteria", "Akceptační kritéria")
SCENARIOS = ("Test scenarios", "Testovací scénáře")
MARKERS = ("Technical marker for AI agents", "Technická značka pro AI agenty")
CRITERIA_QUESTIONS = ("Questions about acceptance criteria", "Otázky k akceptačním kritériím")
TRACKED = ("Tracked security gaps", "Sledované bezpečnostní mezery")
FOLLOW_UP = ("Follow-up task:", "Navazující úkol:")
SEVERITY = {"🔴": "❌", "🟡": "🟡", "🟢": "🟢"}
SCENARIO_COLOURS = {"❌": "#ae2e24", "✅": "#216e4e"}
TYPE = re.compile(r"\((security|bug|tests|refactor|performance|documentation)\):")
AREA = re.compile(r"^ \([^()·]{1,60} · (?:BASE → HEAD|HEAD)\) ")
FINDING_REFERENCE = re.compile(r"(?:Finding|Nález): ([1-9][0-9]*)")
PULL_FILES = re.compile(r"https://github\.com/[^/]+/[^/]+/pull/([1-9][0-9]*)/files")


def expand_title(node):
    return node.get("attrs", {}).get("title", "") if node["type"] == "expand" else ""


def text(node):
    return "".join(child.get("text", "") for child in node.get("content", []))


def title_without_status(node):
    return expand_title(node).removeprefix("✅ ").removeprefix("⚠️ ").removeprefix("❌ ")


def text_node(value, *marks):
    return {"type": "text", "text": value, **({"marks": list(marks)} if marks else {})}


def strong(value, colour=None):
    marks = [{"type": "strong"}]
    if colour:
        marks.append({"type": "textColor", "attrs": {"color": colour}})
    return text_node(value, *marks)


def paragraph(*content):
    nodes = []
    for node in content:
        if (nodes and node["type"] == nodes[-1]["type"] == "text"
                and node.get("marks", []) == nodes[-1].get("marks", [])):
            nodes[-1] = {**nodes[-1], "text": nodes[-1]["text"] + node["text"]}
        else:
            nodes.append(node)
    return {"type": "paragraph", "content": nodes}


def heading(value):
    return {**paragraph(text_node(value)), "type": "heading", "attrs": {"level": 4}}


def listing(items, *, ordered=False):
    return {"type": "orderedList" if ordered else "bulletList", "content": items}


def expand(title, content):
    return {"type": "expand", "attrs": {"title": title}, "content": content}


def finding_meta(item):
    nodes = item["content"][0].get("content", [])
    if len(nodes) < 3 or nodes[0].get("text", "").strip() not in SEVERITY:
        return None
    kind = TYPE.fullmatch(nodes[1].get("text", ""))
    if kind is None:
        return None
    colour = next((mark["attrs"]["color"] for mark in nodes[1].get("marks", []) if mark["type"] == "textColor"), None)
    return SEVERITY[nodes[0]["text"].strip()], kind[1], colour


def finding_item(item, meta, language):
    icon, kind, colour = meta
    first, *details = item["content"]
    body = first["content"][2:]
    body[0]["text"] = AREA.sub(" ", body[0].get("text", "")).lstrip()
    body = [node for node in body if node.get("text") != ""]
    title = body[0]["text"]
    if {"type": "strong"} in body[0].get("marks", []):
        body = body[1:]
        if body and body[0]["type"] == "text":
            body[0]["text"] = body[0]["text"].removeprefix(".").lstrip()
    else:
        first_sentence = re.split(r"(?<=[.!?])\s+", title, maxsplit=1)
        title = first_sentence[0].rstrip(".")
        body = ([text_node(first_sentence[1])] if len(first_sentence) > 1 else []) + body[1:]
    body = [node for node in body if node.get("text") != ""]
    content = [paragraph(strong(f"{icon} {title}", colour), text_node(f" ({kind})"))]
    if body:
        content.append(paragraph(*body))

    for node in details:
        nodes = node.get("content", [])
        if node["type"] == "paragraph" and nodes and nodes[0].get("text") in ("How to fix:", "Jak opravit:"):
            gap = nodes[1].get("text", "") if len(nodes) > 1 else ""
            if gap.startswith(" "):
                nodes[1]["text"] = gap[1:]
            nodes[0] = strong("Oprava: " if language else "Fix: ")
            node["content"] = [part for part in nodes if part.get("text") != ""]
        content.append(node)

    return {**item, "content": content}


def sentence(content):
    result = list(content)
    if not result:
        return []
    last = result[-1].get("text", "").rstrip()
    if not last.endswith((".", "!", "?")):
        result.append(text_node("."))
    return [*result, text_node(" ")]


def scenario_item(item):
    title, *details = item["content"]
    first = title["content"][0].get("text", "")
    icon, separator, label = first.partition(" ")
    if not separator or icon not in ("✅", "❌", "⚠️") or len(details) not in (4, 5):
        raise ValueError("Invalid Jira review scenario")

    reference = FINDING_REFERENCE.fullmatch(text(details[4])) if len(details) == 5 else None
    if len(details) == 5 and (reference is None or icon != "❌"):
        raise ValueError("Only a failed scenario may name its review finding")
    nodes = [strong((icon + " " if icon != "⚠️" else "") + label.rstrip("."), SCENARIO_COLOURS.get(icon)), text_node(". ")]
    locality = "".join(node.get("text", "") for node in title["content"][1:]).strip()
    if locality and locality not in ("(lokálně: ano)", "(locally: yes)"):
        nodes.extend([text_node(locality), text_node(" ")])

    for position, detail in enumerate(details[:4]):
        # A pending item describes the interactive action; its result can still explain why it remains pending.
        content = detail["content"][1:]
        if content and content[0]["type"] == "text":
            content[0]["text"] = content[0]["text"].lstrip()
        if position == 3 and content and content[0]["type"] == "text":
            status = re.match(r"(?:Neprošlo|Failed|Prošlo|Passed)\b[^,.!:;?]*", content[0]["text"], re.I)
            if status:
                label = status[0].rstrip()
                content = [strong(label), text_node(content[0]["text"][len(label):]), *content[1:]]
        nodes.extend(sentence([node for node in content if node.get("text") != ""]))

    if nodes[-1].get("text") == " ":
        nodes.pop()
    return icon, paragraph(*nodes), int(reference[1]) if reference else None


def criteria_questions(block):
    return [item for section in block.get("content", []) if section["type"] == "bulletList"
            for item in section["content"] if "?" in text(item["content"][0])]


def review_group(findings, scenarios, questions, czech):
    content, numbered, links = [], [], []
    fixes, follow_ups = [], []
    tracked = False
    for node in findings["content"]:
        linked = [part for part in node.get("content", []) if any(
            mark["type"] == "link" and PULL_FILES.fullmatch(mark["attrs"]["href"])
            for mark in part.get("marks", []))]
        if node["type"] == "paragraph" and linked:
            label = "Celá změna na GitHubu" if czech else "Full change on GitHub"
            links.extend(text_node(label, *part["marks"]) for part in linked)
        elif node["type"] == "bulletList":
            for item in node["content"]:
                meta = None if tracked else finding_meta(item)
                if meta is not None:
                    rendered = finding_item(item, meta, czech)
                    follow_up = any(text(detail).startswith(FOLLOW_UP) for detail in item["content"][1:]
                                    if detail["type"] == "paragraph")
                    group = follow_ups if follow_up else fixes
                    if not group:
                        section = (("Follow-up tasks", "Navazující úkoly") if follow_up
                                   else ("What to fix before merging", "Co opravit před sloučením"))
                        content.extend([heading(section[czech]), listing(group, ordered=True)])
                    group.append(rendered)
                    numbered.append(rendered)
                elif content and content[-1]["type"] == "bulletList":
                    content[-1]["content"].append(item)
                else:
                    content.append(listing([item]))
        else:
            if node["type"] == "heading" and text(node) in TRACKED:
                tracked = True
            content.append(node)

    checks = {"✅": [], "❌": [], "⚠️": []}
    failed = False
    for node in scenarios.get("content", []):
        if node["type"] != "orderedList":
            continue
        for item in node["content"]:
            icon, check, reference = scenario_item(item)
            failed = failed or icon == "❌"
            if reference is None:
                checks[icon].append({"type": "listItem", "content": [check]})
            else:
                if reference > len(numbered):
                    raise ValueError("Jira review scenario refers to an absent finding")
                finding = numbered[reference - 1]["content"]
                after = next((i for i, part in enumerate(finding) if part["type"] == "paragraph" and
                              part["content"][0].get("text") in ("Fix: ", "Oprava: ")), len(finding))
                finding.insert(after, check)

    if questions:
        content.extend([heading(CRITERIA_QUESTIONS[czech]), listing(questions)])
    for icon, label in (("❌", "Co neprošlo" if czech else "What failed"), ("✅", "Co prošlo lokálně" if czech else "What passed locally")):
        if checks[icon]:
            content.extend([heading(label), listing(checks[icon])])

    status = ("❌" if failed or any(text(item["content"][0]).startswith("❌ ") for item in numbered)
              else expand_title(findings).split(" ", 1)[0])
    blocks = [expand(f"{status} {FINDINGS[czech]}", content)]
    if checks["⚠️"]:
        pending_title = "Co interaktivně otestovat před sloučením" if czech else "What to test interactively before merging"
        account_restriction = ("vybrané testovací účty" if czech else "selected test accounts")
        context = [node for node in scenarios["content"] if node["type"] == "paragraph"
                   and account_restriction in text(node).casefold()]
        blocks.append(expand("⚠️ " + pending_title, [*context, listing(checks["⚠️"])]))
    return blocks, links


def present_review_summary(document, *, keep_opening=False):
    """Keep the original ADF available for evidence and screenshot matching."""
    document = deepcopy(document)
    original = document["content"]
    content, links, questions = [], [], []
    for index, node in enumerate(original):
        title = title_without_status(node)
        if title in CRITERIA:
            questions.extend(criteria_questions(node))
        elif title in FINDINGS:
            following = original[index + 1] if index + 1 < len(original) else {}
            scenarios = following if following and title_without_status(following) in SCENARIOS else {}
            blocks, references = review_group(node, scenarios, questions, title == FINDINGS[1])
            content.extend(blocks)
            links.extend(references)
            questions = []
        elif title not in SCENARIOS and (keep_opening or index != 0 or node["type"] != "paragraph" or any(
                mark["type"] == "link" for part in node.get("content", []) for mark in part.get("marks", []))):
            content.append(node)

    if len(links) > 1:
        for link in links:
            number = next(match[1] for mark in link["marks"] if mark["type"] == "link"
                          and (match := PULL_FILES.fullmatch(mark["attrs"]["href"])))
            link["text"] += f" (PR #{number})"
    content.extend(paragraph(link) for link in links)
    return {**document, "content": content}


if __name__ == "__main__":
    json.dump(present_review_summary(json.load(sys.stdin)), sys.stdout, ensure_ascii=False)
    sys.stdout.write("\n")
