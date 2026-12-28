#!/usr/bin/env bash
# 克隆、合并并校验 zhv2 / env2 权重（GitHub 主仓优先，Gitee 镜像自动回退）
# 用法：./get_models.sh [目标目录，默认 engine/models]
set -euo pipefail
DEST="${1:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/models}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

clone_model() {
  local repo="$1" short="${1#eaigc-model-}"
  if git clone --depth 1 "https://github.com/Asnakemood/${repo}.git" "$TMP/${short}" 2>/dev/null; then
    echo "已从 GitHub 克隆 ${repo}"
  else
    echo "GitHub 拉取失败，改用 Gitee 镜像：${repo}"
    git clone --depth 1 "https://gitee.com/asnakemood/${repo}.git" "$TMP/${short}"
  fi
}

echo "目标目录：$DEST"
clone_model eaigc-model-zhv2
clone_model eaigc-model-env2
"$TMP/zhv2/install.sh" "$DEST"
"$TMP/env2/install.sh" "$DEST"

echo "完成：$DEST/zhv2、$DEST/env2"
echo "启动引擎前设置 EAIGC_MODELS_DIR=$DEST"
