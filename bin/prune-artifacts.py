#!/usr/bin/env python3
"""Retain the last two verified resumable checkpoints, not a history of exports."""
import json
import os
import re
import subprocess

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
merged = {a["workflow_run"]["id"] for a in states}
temporary = {"atlas-metrics", "atlas-delta", "atlas-repair", "atlas-data", "atlas-review-repair", "atlas-api-delta"}
for a in artifacts:
    source = a["workflow_run"]["id"]
    name = a["name"]
    recoverable = re.fullmatch(r"atlas-(?:api-)?delta-v1-([0-9]+)", name)
    remove = (
        (name in {"atlas-state", "atlas-plan", "atlas-api-plan"} and source in merged and source not in keep)
        or ((name in temporary or recoverable) and source in merged)
    )
    if remove:
        if os.environ.get("ATLAS_PRUNE_DRY_RUN") == "1":
            print(f"Would remove superseded {name} from run {source}")
            continue
        subprocess.run(["gh", "api", "-X", "DELETE", f"repos/{repo}/actions/artifacts/{a['id']}"], check=True)
        print(f"Removed superseded {name} from run {source}")
print("Retained checkpoint runs:", sorted(keep))
