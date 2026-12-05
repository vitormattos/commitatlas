#!/usr/bin/env python3
"""Find sealed delta artifacts tied to the exact pinned checkpoint."""
import json
import os
import subprocess


def eligible(artifact, details, repo_id, current_run):
    run = artifact.get("workflow_run") or {}
    return (
        not artifact.get("expired", True)
        and run.get("id") != current_run
        and run.get("head_branch") == "main"
        and run.get("repository_id") == repo_id
        and run.get("head_repository_id") == repo_id
        and details.get("id") == run.get("id")
        and details.get("status") == "completed"
        and details.get("path") == ".github/workflows/publish.yml"
        and details.get("event") in {"push", "schedule", "workflow_dispatch"}
        and details.get("head_branch") == "main"
        and (details.get("head_repository") or {}).get("id") == repo_id
    )


def api(path):
    return json.loads(subprocess.check_output(["gh", "api", path], timeout=30))


def main():
    repo = os.environ["GITHUB_REPOSITORY"]
    repo_id = int(os.environ["GITHUB_REPOSITORY_ID"])
    current_run = int(os.environ["GITHUB_RUN_ID"])
    base = os.environ.get("BASE_ARTIFACT", "")
    out = os.environ["GITHUB_OUTPUT"]
    if base and not base.isdecimal():
        raise ValueError("Invalid base artifact")
    results = {}
    details = {}
    for kind, name in (("archive", "atlas-delta-v1"), ("api", "atlas-api-delta-v1")):
        found = ""
        if base and base != "0":
            full = f"{name}-{base}"
            data = api(f"repos/{repo}/actions/artifacts?name={full}&per_page=100")
            for a in sorted(data["artifacts"], key=lambda a: (a["created_at"], a["id"]), reverse=True):
                run = a.get("workflow_run") or {}
                rid = run.get("id")
                if a["name"] != full or not rid or rid == current_run or a["expired"]:
                    continue
                if run.get("head_repository_id") != repo_id or run.get("head_branch") != "main":
                    continue
                if rid not in details:
                    details[rid] = api(f"repos/{repo}/actions/runs/{rid}")
                if eligible(a, details[rid], repo_id, current_run):
                    found = str(rid)
                    break
        results[kind] = found
    with open(out, "a") as f:
        for kind, run in results.items():
            f.write(f"recover_{kind}={run}\n")
            if run:
                print(f"Will recover {kind} delta from run {run}, pinned base artifact {base}")


if __name__ == "__main__":
    main()
