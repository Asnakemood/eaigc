#!/usr/bin/env python3
"""下载两个 Apache-2.0 检测器权重到 engine/models（约 870MB）。

用法：python scripts/fetch_models.py [目标目录，默认 models]
"""
from pathlib import Path
import sys
from huggingface_hub import snapshot_download

base = Path(sys.argv[1] if len(sys.argv) > 1 else "models")
base.mkdir(parents=True, exist_ok=True)
for repo, folder in [
    ("yuchuantian/AIGC_detector_zhv2", "zhv2"),
    ("yuchuantian/AIGC_detector_env2", "env2"),
]:
    print(f"downloading {repo} -> {base / folder}")
    snapshot_download(repo_id=repo, local_dir=str(base / folder), local_dir_use_symlinks=False, resume_download=True)
print("done")
