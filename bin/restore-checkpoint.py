#!/usr/bin/env python3
"""Restore one verified logical journal over its exact full parent artifact."""
import json
import os
from pathlib import Path
import subprocess
import shutil
import sys
import tempfile


def api(repo, path):
    return json.loads(subprocess.check_output(["gh", "api", f"repos/{repo}" + (f"/{path}" if path else "")], timeout=30))


def parent_artifact(repo, journal):
    artifact_id = journal["parent_artifact"]
    run_id = journal["parent_run"]
    if type(artifact_id) is not int or type(run_id) is not int or min(artifact_id, run_id) < 1:
        raise ValueError("Invalid journal parent IDs")
    a = api(repo, f"actions/artifacts/{artifact_id}")
    r = api(repo, f"actions/runs/{run_id}")
    repository_id = api(repo, "")["id"]
    wr = a.get("workflow_run") or {}
    if (
        a.get("id") != artifact_id or a.get("name") != "atlas-state" or a.get("expired")
        or wr.get("id") != run_id or wr.get("repository_id") != repository_id
        or wr.get("head_repository_id") != repository_id or wr.get("head_branch") != "main"
        or r.get("id") != run_id or r.get("status") != "completed"
        or r.get("path") != ".github/workflows/publish.yml"
        or r.get("head_branch") != "main" or (r.get("head_repository") or {}).get("id") != repository_id
    ):
        raise ValueError("Journal parent is not the pinned trusted full checkpoint")
    return run_id, int(a["size_in_bytes"])


def restore(repo, directory):
    directory = Path(directory).resolve()
    journal_path = directory / "checkpoint-journal.json"
    if not journal_path.exists():
        if not (directory / "atlas.sqlite").is_file():
            raise RuntimeError("No full checkpoint or journal found")
        return False
    j = json.loads(journal_path.read_text())
    if j.get("version") != 1:
        raise ValueError("Unsupported journal protocol")
    if (directory / "atlas.sqlite").exists():
        raise RuntimeError("Ambiguous full checkpoint and journal")
    run, compressed_bytes = parent_artifact(repo, j)
    if shutil.which("php") is None:
        raise RuntimeError("PHP replay runtime is unavailable; preserving previous checkpoint")
    if shutil.disk_usage(directory).free < max(5*1024**3, compressed_bytes*6):
        raise RuntimeError("Insufficient disk reserve for full journal parent")
    root = Path(__file__).resolve().parent.parent
    with tempfile.TemporaryDirectory(prefix="parent-", dir=directory) as temp:
        subprocess.run(["gh", "run", "download", str(run), "-R", repo, "-n", "atlas-state", "-D", temp], check=True, timeout=900)
        parent = Path(temp) / "atlas.sqlite"
        if not parent.is_file() or (Path(temp) / "checkpoint-journal.json").exists():
            raise RuntimeError("Journal chains must have exactly one full parent")
        # The parent generation and every logical table row are checked by PHP.
        subprocess.run(["php", "-d", "memory_limit=512M", str(root / "bin/checkpoint-journal.php"), "replay", str(parent), str(directory)], check=True, timeout=1200)
        os.replace(parent, directory / "atlas.sqlite")
    (directory / "restored-journal").write_text("1\n")
    for name in ("archive.sqlite", "api.sqlite", "checkpoint-journal.json"):
        (directory / name).unlink()
    return True


if __name__ == "__main__":
    if len(sys.argv) != 3:
        raise SystemExit("Usage: restore-checkpoint.py OWNER/REPO DIRECTORY")
    restore(sys.argv[1], sys.argv[2])
