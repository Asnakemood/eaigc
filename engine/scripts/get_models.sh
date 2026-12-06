#!/usr/bin/env bash
# 从 Gitee 模型仓库克隆、合并并校验 zhv2 / env2 权重
# 用法：./get_models.sh [目标目录，默认 engine/models]
set -euo pipefail
DEST="${1:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/models}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

echo "目标目录：$DEST"
git clone --depth 1 https://gitee.com/asnakemood/eaigc-model-zhv2.git "$TMP/zhv2"
git clone --depth 1 https://gitee.com/asnakemood/eaigc-model-env2.git "$TMP/env2"
"$TMP/zhv2/install.sh" "$DEST"
"$TMP/env2/install.sh" "$DEST"

echo "完成：$DEST/zhv2、$DEST/env2"
echo "启动引擎前设置 EAIGC_MODELS_DIR=$DEST"
