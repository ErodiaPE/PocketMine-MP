#!/usr/bin/env python3
"""
Free AI-assisted conflict & test-failure resolver for ErodiaPE upstream-sync PRs.
Uses GitHub Models (https://models.github.ai/inference/chat/completions) with the
built-in GITHUB_TOKEN (`permissions: models: read`) — zero external API keys needed.
"""

from __future__ import annotations

import argparse
import json
import os
import pathlib
import subprocess
import sys
import urllib.error
import urllib.request

ENDPOINT = "https://models.github.ai/inference/chat/completions"
MODELS = ("openai/gpt-4.1", "openai/gpt-4o", "openai/gpt-4.1-mini")
MAX_CONFLICT_FILES = 6
MAX_FILE_BYTES = 64 * 1024
PROTECTED_PREFIXES = (".github/workflows/",)
PROTECTED_EXACT = {"composer.lock", "package-lock.json", ".gitmodules"}
CONFLICT_MARKERS = ("<<<<<<<", "=======", ">>>>>>>")


def is_protected(rel_path: str) -> bool:
    norm = rel_path.replace("\\", "/")
    while norm.startswith("./"):
        norm = norm[2:]
    if norm in PROTECTED_EXACT or norm.endswith(".phar"):
        return True
    return any(norm.startswith(prefix) for prefix in PROTECTED_PREFIXES)


def has_conflict_markers(text: str) -> bool:
    for line in text.splitlines():
        if any(line.startswith(m) for m in CONFLICT_MARKERS):
            return True
    return False


def call_github_models(token: str, system_prompt: str, user_prompt: str) -> dict:
    last_err = "no model attempted"
    for model in MODELS:
        payload = json.dumps(
            {
                "model": model,
                "temperature": 0.1,
                "response_format": {"type": "json_object"},
                "messages": [
                    {"role": "system", "content": system_prompt},
                    {"role": "user", "content": user_prompt},
                ],
            }
        ).encode("utf-8")
        req = urllib.request.Request(
            ENDPOINT,
            data=payload,
            method="POST",
            headers={
                "Authorization": f"Bearer {token}",
                "Content-Type": "application/json",
                "Accept": "application/vnd.github+json",
                "User-Agent": "ErodiaPE-upstream-sync",
            },
        )
        try:
            with urllib.request.urlopen(req, timeout=90) as resp:
                body = json.loads(resp.read().decode("utf-8"))
            content = body["choices"][0]["message"]["content"]
            return json.loads(content)
        except (urllib.error.URLError, urllib.error.HTTPError, KeyError, json.JSONDecodeError, TimeoutError) as exc:
            last_err = f"{model}: {exc}"
            continue
    raise RuntimeError(f"GitHub Models request failed ({last_err})")


def git_output(*args: str) -> str:
    res = subprocess.run(["git", *args], capture_output=True, text=True, check=False)
    return res.stdout.strip()


def resolve_conflicts(token: str, upstream_ref: str, report_path: pathlib.Path) -> int:
    raw = git_output("diff", "--name-only", "--diff-filter=U")
    files = [f for f in raw.splitlines() if f.strip()]
    if not files:
        report_path.write_text("No conflicted files found.\n", encoding="utf-8")
        return 0

    if len(files) > MAX_CONFLICT_FILES:
        report_path.write_text(
            f"AI skipped: {len(files)} conflicted files exceed safety limit ({MAX_CONFLICT_FILES}).\n"
            + "\n".join(f"- `{f}`" for f in files)
            + "\n",
            encoding="utf-8",
        )
        return 1

    protected = [f for f in files if is_protected(f)]
    if protected:
        report_path.write_text(
            "AI skipped: conflict touches protected file(s) requiring human review:\n"
            + "\n".join(f"- `{f}`" for f in protected)
            + "\n",
            encoding="utf-8",
        )
        return 1

    custom_commits = git_output("log", f"{upstream_ref}..HEAD", "--oneline", "-n", "25")
    upstream_commits = git_output("log", f"HEAD..{upstream_ref}", "--oneline", "-n", "25")

    system_prompt = (
        "You are a senior engineer resolving git merge conflicts between ErodiaPE's fork (HEAD) "
        "and upstream axolotl-pm.\n"
        "Rules:\n"
        "1. Preserve BOTH upstream bugfixes/features AND ErodiaPE's custom optimizations unless they directly contradict.\n"
        "2. Do NOT refactor unrelated lines or add features.\n"
        "3. If the conflict is ambiguous, risky (security/crypto/data-integrity), or requires a human decision, "
        'return {"confidence": "low", "summary": "<why>", "content": ""}.\n'
        '4. Otherwise return strict JSON: {"confidence": "high", "summary": "<1-2 concise sentences>", "content": "<complete resolved file>"}.'
    )

    summaries: list[str] = []
    for rel in files:
        path = pathlib.Path(rel)
        if not path.is_file():
            report_path.write_text(f"AI skipped: `{rel}` is a delete/modify conflict requiring human review.\n", encoding="utf-8")
            return 1
        data = path.read_bytes()
        if b"\x00" in data or len(data) > MAX_FILE_BYTES:
            report_path.write_text(f"AI skipped: `{rel}` is binary or larger than {MAX_FILE_BYTES} bytes.\n", encoding="utf-8")
            return 1
        text = data.decode("utf-8", errors="strict")
        if not has_conflict_markers(text):
            report_path.write_text(f"AI skipped: `{rel}` has no standard conflict markers.\n", encoding="utf-8")
            return 1

        user_prompt = (
            f"File: {rel}\n\n"
            f"Recent ErodiaPE commits (HEAD):\n{custom_commits}\n\n"
            f"Incoming upstream commits ({upstream_ref}):\n{upstream_commits}\n\n"
            f"Conflicted file contents:\n```\n{text}\n```"
        )
        try:
            result = call_github_models(token, system_prompt, user_prompt)
        except Exception as exc:
            report_path.write_text(f"AI could not run on `{rel}`: {exc}\n", encoding="utf-8")
            return 1

        confidence = str(result.get("confidence", "low")).lower()
        summary = str(result.get("summary", "")).strip() or "No summary provided"
        content = result.get("content", "")
        if confidence != "high" or not isinstance(content, str) or not content or has_conflict_markers(content):
            report_path.write_text(
                f"AI requested human review on `{rel}` (confidence={confidence}): {summary}\n",
                encoding="utf-8",
            )
            return 1

        path.write_text(content, encoding="utf-8", newline="\n" if "\r\n" not in text else "\r\n")
        subprocess.run(["git", "add", rel], check=True)
        summaries.append(f"- `{rel}`: {summary}")

    report_path.write_text("AI resolved merge conflicts:\n" + "\n".join(summaries) + "\n", encoding="utf-8")
    return 0


def fix_tests(token: str, log_path: pathlib.Path, report_path: pathlib.Path) -> int:
    if not log_path.is_file():
        report_path.write_text("AI skipped: test log not found.\n", encoding="utf-8")
        return 1

    test_log = log_path.read_text(encoding="utf-8", errors="replace")[-12000:]
    diff_stat = git_output("diff", "--stat", "HEAD~1..HEAD")
    diff_body = git_output("diff", "HEAD~1..HEAD")[:16000]

    system_prompt = (
        "You are a senior engineer diagnosing a CI test failure right after an upstream merge into ErodiaPE.\n"
        "Return strict JSON:\n"
        '{"confidence": "high"|"low", "summary": "<1-2 concise sentences>", '
        '"edits": [{"path": "<repo-relative path>", "search": "<exact unique substring>", "replace": "<replacement>"}]}\n'
        "Rules:\n"
        "- Only propose minimal, surgical fixes directly caused by the merge.\n"
        "- Never edit .github/workflows/, lockfiles, or .gitmodules.\n"
        '- If unsure or the fix is non-trivial, return confidence="low" with empty edits.'
    )
    user_prompt = (
        f"Merge diff summary:\n{diff_stat}\n\n"
        f"Merge diff (truncated):\n{diff_body}\n\n"
        f"Failing test output (tail):\n{test_log}"
    )
    try:
        result = call_github_models(token, system_prompt, user_prompt)
    except Exception as exc:
        report_path.write_text(f"AI test-fix could not run: {exc}\n", encoding="utf-8")
        return 1

    confidence = str(result.get("confidence", "low")).lower()
    summary = str(result.get("summary", "")).strip() or "No summary provided"
    edits = result.get("edits", [])
    if confidence != "high" or not isinstance(edits, list) or not edits or len(edits) > 8:
        report_path.write_text(f"AI requested human review for test failure: {summary}\n", encoding="utf-8")
        return 1

    applied: list[str] = []
    for edit in edits:
        if not isinstance(edit, dict):
            return 1
        rel = str(edit.get("path", "")).strip()
        search = edit.get("search", "")
        replace = edit.get("replace", "")
        if not rel or is_protected(rel) or not isinstance(search, str) or not isinstance(replace, str) or not search:
            report_path.write_text(f"AI proposed an invalid or protected edit on `{rel}`.\n", encoding="utf-8")
            return 1
        path = pathlib.Path(rel)
        if not path.is_file():
            report_path.write_text(f"AI proposed editing missing file `{rel}`.\n", encoding="utf-8")
            return 1
        original = path.read_text(encoding="utf-8")
        if original.count(search) != 1:
            report_path.write_text(f"AI edit search block did not match uniquely in `{rel}`.\n", encoding="utf-8")
            return 1
        path.write_text(original.replace(search, replace, 1), encoding="utf-8")
        subprocess.run(["git", "add", rel], check=True)
        applied.append(f"`{rel}`")

    report_path.write_text(f"AI applied surgical test fix ({', '.join(applied)}): {summary}\n", encoding="utf-8")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--mode", choices=("conflicts", "fix-tests"), required=True)
    parser.add_argument("--upstream", default="upstream/stable")
    parser.add_argument("--test-log", type=pathlib.Path)
    parser.add_argument("--report-out", type=pathlib.Path, required=True)
    args = parser.parse_args()

    token = os.environ.get("GITHUB_MODELS_TOKEN") or os.environ.get("GITHUB_TOKEN", "")
    if not token:
        args.report_out.write_text("AI skipped: GITHUB_TOKEN is missing.\n", encoding="utf-8")
        return 1

    if args.mode == "conflicts":
        return resolve_conflicts(token, args.upstream, args.report_out)
    return fix_tests(token, args.test_log or pathlib.Path("test-output.log"), args.report_out)


if __name__ == "__main__":
    sys.exit(main())
