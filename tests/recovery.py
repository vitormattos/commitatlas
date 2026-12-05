"""Offline recovery selection tests: a public PR or different repository is never trusted."""
import copy
import importlib.util
from pathlib import Path

path = Path(__file__).resolve().parents[1] / "bin" / "recover-deltas.py"
spec = importlib.util.spec_from_file_location("recovery", path)
recovery = importlib.util.module_from_spec(spec)
spec.loader.exec_module(recovery)

artifact = {
    "expired": False,
    "workflow_run": {"id": 11, "repository_id": 22, "head_repository_id": 22, "head_branch": "main"},
}
details = {
    "id": 11, "status": "completed", "path": ".github/workflows/publish.yml",
    "event": "schedule", "head_branch": "main", "head_repository": {"id": 22},
}
assert recovery.eligible(artifact, details, 22, 12)
assert not recovery.eligible(artifact, details, 22, 11)
for key, val in (("status", "in_progress"), ("event", "pull_request"), ("path", ".github/workflows/other.yml"), ("head_branch", "test"), ("head_repository", {"id": 33})):
    bad = {**details, key: val}
    assert not recovery.eligible(artifact, bad, 22, 12), key
bad = copy.deepcopy(artifact)
bad["workflow_run"]["head_repository_id"] = 33
assert not recovery.eligible(bad, details, 22, 12)
assert not recovery.eligible({**artifact, "expired": True}, details, 22, 12)
print("Recovery provenance tests passed.")
