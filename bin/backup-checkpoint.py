#!/usr/bin/env python3
"""Keep an independently verified local copy of the current authoritative checkpoint."""
import fcntl
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import tempfile

repo = "vitormattos/commitatlas"
root = Path(os.environ.get("ATLAS_BACKUP_DIR", Path.home()/".local/state/commitatlas"))
root.mkdir(parents=True, exist_ok=True, mode=0o700)
os.chmod(root, 0o700)
with (root/"lock").open("w") as lock:
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    artifacts = json.loads(subprocess.check_output([
        "gh","api",f"repos/{repo}/actions/artifacts?name=atlas-state&per_page=100"
    ]))["artifacts"]
    latest = max((a for a in artifacts if not a["expired"]),key=lambda a:(a["created_at"],a["id"]),default=None)
    if latest is None:
        raise SystemExit("No unexpired production checkpoint found; preserving local backups")
    target = root/f'checkpoint-{latest["id"]}.sqlite'
    if target.exists():
        print(f'Already backed up artifact {latest["id"]}')
        raise SystemExit(0)
    if shutil.disk_usage(root).free < max(5*1024**3,latest["size_in_bytes"]*6):
        raise SystemExit("Insufficient disk space for verified backup; preserving previous copies")
    with tempfile.TemporaryDirectory(dir=root,prefix="incoming-") as temp:
        subprocess.run(["gh","run","download",str(latest["workflow_run"]["id"]),"-R",repo,"-n","atlas-state","-D",temp],check=True,timeout=600)
        if (Path(temp)/"checkpoint-journal.json").exists():
            # The helper verifies exact parent provenance and replay. If PHP
            # is unavailable on a backup host, fail without rotating backups.
            subprocess.run(["python3",str(Path(__file__).resolve().parent/"restore-checkpoint.py"),repo,temp],check=True,timeout=1800)
        source = Path(temp)/"atlas.sqlite"
        with sqlite3.connect(f"file:{source}?mode=ro",uri=True) as db:
            if db.execute("PRAGMA quick_check").fetchone()[0] != "ok":
                raise RuntimeError("Invalid checkpoint")
            accounts = db.execute("SELECT count(*) FROM actors").fetchone()[0]
            hours = db.execute("SELECT count(*) FROM hours").fetchone()[0]
            if accounts == 0:
                raise RuntimeError("Empty checkpoint")
        os.chmod(source,0o600)
        with source.open("rb") as f:
            os.fsync(f.fileno())
        source.replace(target)
        meta = {"artifact":latest["id"],"run":latest["workflow_run"]["id"],"created_at":latest["created_at"],"accounts":accounts,"hours":hours}
        manifest = root/"latest.json.tmp"
        manifest.write_text(json.dumps(meta)+"\n")
        manifest.replace(root/"latest.json")
        print(json.dumps(meta))
    # Keep two verified checkpoints; never remove the previous one until the new one is safe.
    for old in sorted(root.glob("checkpoint-*.sqlite"),key=lambda p:p.stat().st_mtime,reverse=True)[2:]:
        old.unlink()
