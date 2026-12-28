# 检测引擎（Core v1.4）

FastAPI 服务，提供文档检测、PDF 报告与健康检查。除 `requirements.txt` 中的 Python 依赖外，只依赖两个可选模型目录。

## 目录

```
engine/
├── eaigc_api.py          # HTTP 层：鉴权、缓存、结果组装
├── report_v2.py          # 三页 A4 报告（Jinja2 → Chromium → AES-256）
├── report_builder.py     # 旧版 HTML/PDF 构建（WeasyPrint，保留兼容）
├── core_v2/
│   ├── engine.py         # CoreV2：分章、三轴融合、策略判定
│   ├── features.py       # 特征、参考统计、线性打分
│   ├── learned.py        # 特征 → 概率（线性 / 堆叠）
│   ├── tri_axis.py       # 三轴校准与融合
│   ├── sent_ppl.py       # 句级困惑度
│   ├── sentence_scan.py  # 句级疑似度
│   ├── policy.py         # 长度分档阈值
│   ├── model_v*.json     # 小型权重（入库，可审查）
│   └── model_policy.json # 分档阈值表
├── legacy/               # v1 六信号引擎（detector/main/reporting）
└── scripts/fetch_models.py
```

## 模型

| 目录 | 内容 | 获取 |
| --- | --- | --- |
| `models/zhv2` | 中文分类器（391MB） | `./scripts/get_models.sh` 或 `python scripts/fetch_models.py models` |
| `models/env2` | 英文分类器（477MB） | 同上 |
| `data/lm05` | Qwen2.5-0.5B（约 1GB） | `huggingface-cli download Qwen/Qwen2.5-0.5B --local-dir data/lm05` |
| `corpus/` | 参考语料（可选，仅缓存缺失时使用） | 自备 `.md` 文本 |

`get_models.sh` 从 Gitee 分片仓库克隆并合并：

- https://github.com/Asnakemood/eaigc-model-zhv2
- https://github.com/Asnakemood/eaigc-model-env2

每个仓库含 40MiB 分片、`install.sh`、`SHA256SUMS` 与模型卡；合并后自动校验完整文件 sha256。

`core_v2/reference_stats.json` 已随仓库提供，正常启动不会重建；只有删除它且 `corpus/` 为空时，参考统计才退化为空（分数会偏保守）。

## 运行模式

| 条件 | 行为 | 分数来源 |
| --- | --- | --- |
| 分类器 + LM 都在 | 完整三轴 | A + B + C |
| 只有分类器 | 两轴 | A + B |
| 都没有 | 纯文风 | B |

`EAIGC_PROFILE`：

- `balanced`（默认）：A 0.55 / B 0.45，通用场景；
- `structure`：A 0.15 / B 0.85，适合没有分类器或文本高度模板化；
- `likelihood`：A 0.92 / B 0.08，适合短文本、强依赖分类器。

## 启动

```bash
python3.12 -m venv venv
./venv/bin/pip install torch --index-url https://download.pytorch.org/whl/cpu
./venv/bin/pip install -r ../requirements.txt
./venv/bin/playwright install chromium && ./venv/bin/playwright install-deps chromium

export EAIGC_ENGINE_TOKEN=change-me
export EAIGC_MODELS_DIR=$PWD/models
export EAIGC_LM_DIR=$PWD/data/lm05
./venv/bin/uvicorn eaigc_api:app --host 127.0.0.1 --port 8100 --workers 1
```

## 冒烟测试

```bash
curl -s localhost:8100/health | python3 -m json.tool

curl -s localhost:8100/ \
  -H "X-Engine-Token: change-me" \
  -H 'Content-Type: application/json' \
  -d '{"text":"随着人工智能技术的快速发展，教育领域正在经历深刻变革。本文旨在探讨其对教学方式的影响。"}' \
  | python3 -c "import sys,json; d=json.load(sys.stdin); print(d['rate'], d['report']['document']['label'])"
```

短文本应返回较高的判定线（88），分数低时结论为 `H`，这是策略层的设计，不是 bug。

## 性能

- 模型常驻内存：分类器约 1.6GB，Qwen2.5-0.5B 约 1.5GB（fp32 CPU）。
- 单篇 3000 字检测：分类器 + 文风通常数秒内；开启句级 PPL 后变慢，句数越多越慢。
- 并发：`--workers 1` 时请求串行进入模型，靠站点侧排队；多实例部署需自行做负载均衡。

## 二次开发

- 新增特征：在 `features.py` 的 `document_features()` 加字段，并同步 `SPEC` 权重与 `LearnedScorer` 的特征清单。
- 新增模型版本：训练脚本输出 `model_vXX.json` 后，在 `engine.py` / `tri_axis.py` 的版本选择处加入优先级。
- 改阈值：只改 `model_policy.json`，不要改代码里的硬编码兜底值（兜底只在策略文件缺失时生效）。
- 回归：`python -m compileall .` 保证语法；用固定样本集对比改动前后的档位变化，避免「修一处、坏一片」。
