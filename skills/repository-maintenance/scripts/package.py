#!/usr/bin/env python3
"""Render or apply a reviewed repository-maintenance package. See the skill for usage."""

import argparse
from contextlib import ExitStack
import difflib
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import stat
import subprocess
import sys
import tempfile


DIRECTORY = ".ai-olympus"
PROFILE = f"{DIRECTORY}/maintenance.json"
GUIDE = f"{DIRECTORY}/maintenance-agent.md"
AGENTS = "AGENTS.md"
MARKER = b"<!-- ai-olympus:repository-maintenance -->"
POINTER = b"For repository maintenance, read [.ai-olympus/maintenance.json](.ai-olympus/maintenance.json)."
PHASES = ("install", "update", "verify")


def git(root, *arguments):
    return subprocess.run(
        ["git", "--no-optional-locks", "-C", root, *arguments],
        stdin=subprocess.DEVNULL, capture_output=True, check=True,
        env={
            **os.environ,
            "GIT_ALLOW_PROTOCOL": "",
            "GIT_NO_LAZY_FETCH": "1",
            "GIT_NO_REPLACE_OBJECTS": "1",
        },
    ).stdout


def repository_path(value):
    path = PurePosixPath(value)
    if path.is_absolute() or ".." in path.parts or path.as_posix() != value:
        raise ValueError(f"Expected a repository-relative path: {value!r}")
    return path


def entry(root, revision, path):
    return git(root, "ls-tree", "-z", revision, "--", f":(literal){path}")


def profile(root, revision, plan):
    if plan["revision"] != revision:
        raise ValueError(f"The plan was not inspected at the current revision: {revision}")
    branch = plan["default_branch"]
    if branch is not None:
        git(root, "check-ref-format", f"refs/heads/{branch}")
    blockers = plan["blockers"]
    if not isinstance(blockers, list) or not all(isinstance(reason, str) and reason.strip() for reason in blockers):
        raise ValueError("Expected a list of non-empty blocker reasons.")
    blockers = blockers.copy()
    if branch is None:
        blockers.append("The default branch is unverified.")
    steps = {}
    for phase in PHASES:
        commands = plan["steps"].get(phase, [])
        if not isinstance(commands, list):
            raise ValueError(f"Expected a list of {phase} commands.")
        if not commands:
            blockers.append(f"No evidenced command for {phase}.")
        for step in commands:
            cwd = repository_path(step["cwd"])
            if cwd != PurePosixPath(".") and not entry(root, revision, cwd).startswith(b"040000 tree "):
                raise ValueError(f"Working directory is not a committed directory: {cwd}")
            if not step["command"].strip() or not step["sources"]:
                raise ValueError(f"The {phase} step needs a command and committed evidence.")
            for path, evidence in step["sources"].items():
                repository_path(path)
                if not evidence.strip() or not entry(root, revision, path).startswith((b"100644 blob ", b"100755 blob ")):
                    raise ValueError(f"Missing evidence in a committed regular file: {path}")
        steps[phase] = commands
    return {"version": 1, "default_branch": branch, "blockers": blockers, "steps": steps}


def committed_file(root, revision, path):
    tree_entry = entry(root, revision, path)
    if not tree_entry:
        return None
    if not tree_entry.startswith((b"100644 blob ", b"100755 blob ")):
        raise ValueError(f"Expected a committed regular file at {path}.")
    content = git(root, "cat-file", "blob", f"{revision}:{path}")
    if b"\0" in content:
        raise ValueError(f"Expected a text file at {path}.")
    content.decode("utf-8")
    return content


def agents_addendum(content):
    ending = b"\r\n" if b"\r\n" in content else b"\n"
    addendum = ending.join((MARKER, POINTER, MARKER, b""))
    if MARKER in content:
        if content.count(MARKER) != 2 or addendum not in content:
            raise ValueError("The maintenance block in AGENTS.md was edited or duplicated.")
        return content

    separator = b""
    if content:
        separator = ending if content.endswith(b"\n") else ending * 2
    return content + separator + addendum


def file_patch(path, before, after):
    if before == after:
        return b""
    previous = b"/dev/null" if before is None else f"a/{path}".encode()
    lines = difflib.diff_bytes(
        difflib.unified_diff, io.BytesIO(before or b"").readlines(),
        io.BytesIO(after).readlines(), previous, f"b/{path}".encode(),
    )
    return b"".join(line if line.endswith(b"\n") else line + b"\n\\ No newline at end of file\n" for line in lines)


def render(root, revision, plan):
    directory = entry(root, revision, DIRECTORY)
    if directory and not directory.startswith(b"040000 tree "):
        raise ValueError(f"Expected a committed directory at {DIRECTORY}.")
    after = {
        PROFILE: (json.dumps(profile(root, revision, plan), indent=2, ensure_ascii=False) + "\n").encode(),
        GUIDE: (Path(__file__).resolve().parent.parent / "templates/maintenance-agent.md").read_bytes(),
    }
    before = {path: committed_file(root, revision, path) for path in (*after, AGENTS)}
    if before[AGENTS] is not None:
        after[AGENTS] = agents_addendum(before[AGENTS])
    patch = b"".join(file_patch(path, before[path], content) for path, content in after.items())
    return before, after, patch


def apply(root, before, after):
    pending = {}
    for name, contents in after.items():
        if contents == before[name]:
            continue
        path = root / name
        if path.is_symlink() or path.parent.is_symlink():
            raise ValueError(f"Unexpected symlink at {name}.")
        if path.exists() and not path.is_file():
            raise ValueError(f"Expected a regular working file at {name}.")
        current = path.read_bytes() if path.exists() else None
        if current == contents:
            continue
        if current != before[name]:
            raise ValueError(f"Working file differs from the committed patch base: {name}")
        pending[name] = contents

    written = []
    with ExitStack() as scratch:
        replacements = {}
        for name, contents in pending.items():
            path = root / name
            path.parent.mkdir(exist_ok=True)
            mode = stat.S_IMODE(path.stat().st_mode) if path.exists() else 0o644
            staging_dir = scratch.enter_context(tempfile.TemporaryDirectory(dir=path.parent))
            staged = Path(staging_dir) / path.name
            staged.write_bytes(contents)
            staged.chmod(mode)
            replacements[name] = staged
        try:
            for name, staged in replacements.items():
                staged.replace(root / name)
                written.append(name)
        except OSError as error:
            if written:
                raise OSError(f"{error}. Applied before the error: {', '.join(written)}. Retry the same approved patch.") from error
            raise
    return written


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("mode", choices=("generate", "apply"))
    parser.add_argument("target")
    parser.add_argument("--approved-sha256")
    args = parser.parse_args()
    try:
        root = Path(git(args.target, "rev-parse", "--show-toplevel").decode().rstrip("\n"))
        revision = git(root, "rev-parse", "HEAD").decode().strip()
        before, after, patch = render(root, revision, json.load(sys.stdin))
        digest = hashlib.sha256(patch).hexdigest()
        if args.mode == "apply":
            if args.approved_sha256 != digest:
                raise ValueError("The regenerated patch does not match the approved SHA-256.")
            result = {"written": apply(root, before, after)}
        else:
            prompt = f"Read {GUIDE} and run one repository maintenance pass."
            result = {
                "patch_base": revision,
                "files": {path: contents.decode() for path, contents in after.items()},
                "patch": patch.decode(),
                "sha256": digest,
                "launch_prompt": prompt,
                "codex_command": f'codex "{prompt}"',
            }
        print(json.dumps(result, indent=2, ensure_ascii=False))
    except (OSError, ValueError, KeyError, TypeError, AttributeError, subprocess.CalledProcessError) as error:
        detail = error.stderr.decode(errors="replace").strip() if isinstance(error, subprocess.CalledProcessError) else str(error)
        sys.exit(detail or "Could not prepare the maintenance package.")


if __name__ == "__main__":
    main()
