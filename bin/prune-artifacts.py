#!/usr/bin/env python3
"""Retain the last two verified resumable checkpoints, not a history of exports."""
import json
import os
import re
import subprocess
import tempfile
from pathlib import Path

repo = os.environ["GITHUB_REPOSITORY"]
run = int(os.environ["GITHUB_RUN_ID"])
pages = json.loads(subprocess.check_output([
    "gh", "api", "--paginate", "--slurp", f"repos/{repo}/actions/artifacts?per_page=100"
]))
artifacts = [a for page in pages for a in page["artifacts"] if not a["expired"]]
states = sorted(
    (a for a in artifacts if a["name"] == "atlas-state"),
    key=lambda a: (a["created_at"], a["id"]), reverse=True
)
# Never prune if the verified current checkpoint or its compact plan is absent.
if not any(a["workflow_run"]["id"] == run for a in states):
    raise SystemExit("Current checkpoint not found; refusing cleanup")
if not any(a["name"] == "atlas-plan" and a["workflow_run"]["id"] == run for a in artifacts):
    raise SystemExit("Current compact plan not found; refusing cleanup")
if not any(a["name"] == "atlas-api-plan" and a["workflow_run"]["id"] == run for a in artifacts):
    raise SystemExit("Current API plan not found; refusing cleanup")
keep = {a["workflow_run"]["id"] for a in states[:2]}
# One-level logical journals depend on the exact full parent. Retain it for
# either of the two newest checkpoints; never delete based on a size guess.
by_id = {a["id"]: a for a in states}
anchors = {a["workflow_run"]["id"] for a in artifacts if a["name"] == "atlas-journal-anchor"}
for state in states[:2]:
    source = state["workflow_run"]["id"]
    if source not in anchors:
        continue
    with tempfile.TemporaryDirectory(prefix="atlas-anchor-") as tmp:
        subprocess.run(["gh","run","download",str(source),"-R",repo,"-n","atlas-journal-anchor","-D",tmp],check=True,timeout=60)
        marker = json.loads((Path(tmp)/"checkpoint-journal.json").read_text())
    parent = by_id.get(marker.get("parent_artifact"))
    if not parent or parent["workflow_run"]["id"] != marker.get("parent_run") or parent["workflow_run"]["id"] in anchors:
        raise SystemExit("Missing full journal parent; refusing cleanup")
    keep.add(parent["workflow_run"]["id"])

merged = {a["workflow_run"]["id"] for a in states}
temporary = {"atlas-metrics", "atlas-delta", "atlas-repair", "atlas-data", "atlas-review-repair", "atlas-api-delta"}
for a in artifacts:
    source = a["workflow_run"]["id"]
    name = a["name"]
    recoverable = re.fullmatch(r"atlas-(?:api-)?delta-v1-([0-9]+)", name)
    # A newer successful Pages deployment supersedes its earlier upload
    # artifacts. Retain the current deployment and never remove a pending one.
    old_pages = (
        os.environ.get("DEPLOY_RESULT") == "success"
        and name == "github-pages"
        and source < run
        and a["workflow_run"].get("head_branch") == "main"
        and a["workflow_run"].get("head_repository_id") == int(os.environ.get("GITHUB_REPOSITORY_ID", "0"))
    )
    if old_pages:
        details = json.loads(subprocess.check_output(["gh", "api", f"repos/{repo}/actions/runs/{source}"], timeout=30))
        old_pages = details.get("status") == "completed" and details.get("path") == ".github/workflows/publish.yml"
    remove = (
        old_pages
        or
        (name in {"atlas-state", "atlas-plan", "atlas-api-plan", "atlas-journal-anchor"} and source in merged and source not in keep)
        or ((name in temporary or recoverable) and source in merged)
    )
    if remove:
        if os.environ.get("ATLAS_PRUNE_DRY_RUN") == "1":
            print(f"Would remove superseded {name} from run {source}")
            continue
        subprocess.run(["gh", "api", "-X", "DELETE", f"repos/{repo}/actions/artifacts/{a['id']}"], check=True)
        print(f"Removed superseded {name} from run {source}")
print("Retained checkpoint runs:", sorted(keep))
