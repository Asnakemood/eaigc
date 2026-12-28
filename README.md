# E-AIGC

**中文论文 AIGC 检测引擎与平台**

[![GitHub stars](https://img.shields.io/github/stars/Asnakemood/eaigc?style=social)](https://github.com/Asnakemood/eaigc/stargazers)
[![GitHub forks](https://img.shields.io/github/forks/Asnakemood/eaigc?style=social)](https://github.com/Asnakemood/eaigc/forks)
[![Gitee mirror](https://img.shields.io/badge/mirror-Gitee-c71d23.svg)](https://gitee.com/asnakemood/eaigc)
[![license: MIT](https://img.shields.io/badge/license-MIT-2ea44f.svg)](LICENSE)
[![release](https://img.shields.io/badge/release-v1.1.0-2ea44f.svg)](https://github.com/Asnakemood/eaigc/releases)
[![python](https://img.shields.io/badge/python-3.12-3776AB.svg)](engine/README.md)
[![PRs welcome](https://img.shields.io/badge/PRs-welcome-brightgreen.svg)](CONTRIBUTING.md)

[![3-axis](https://img.shields.io/badge/3--axis-fusion-6f42c1.svg)](#检测原理)
[![length-adaptive](https://img.shields.io/badge/length--adaptive-0b7285.svg)](#判定口径)
[![chapter & sentence](https://img.shields.io/badge/chapter%20%26%20sentence-1c7ed6.svg)](#功能一览)
[![A4 AES-256](https://img.shields.io/badge/A4%20%C2%B7%20AES--256-d9480f.svg)](#功能一览)
[![CPU only](https://img.shields.io/badge/CPU--only-555.svg)](#性能与容量)
[![wiki](https://img.shields.io/badge/docs-wiki-8e44ad.svg)](https://github.com/Asnakemood/eaigc/wiki)

> 三轴融合 · 长度自适应阈值 · 章节 / 句级定位 · 三页 A4 加密报告
>
> **托管**：GitHub 主仓 · [Gitee 镜像同步](https://gitee.com/asnakemood/eaigc)（代码、数据、模型、Wiki 双端一致）

输入一篇论文、作业或稿件，输出 **0–100 疑似度**、按长度自适应的判定档位、可疑章节与句子，以及可直接交付的三页 A4 加密报告。

面向学校、期刊与内容平台的**人工复核**场景：先把最值得看的段落排到前面，而不是替代人下结论。

| 三轴融合 | 长度自适应 | 章节 / 句级定位 | 三页加密报告 |
| :---: | :---: | :---: | :---: |
| 分类器 + 文风 + 困惑度 | 88 / 84 / 70 / 46 四档阈值 | 精确到段落与句子 | A4 · AES-256 · 可核验编号 |

仓库包含两部分：

- **检测引擎**：Core v1.4，三轴融合，CPU 可运行，提供 HTTP 接口；
- **检测平台**：可自部署的 Web 端，含登录、任务队列、报告、工单与后台。

![首页](site/docs/assets/01-home.png)


## 目录

- [项目定位](#项目定位)
- [功能一览](#功能一览)
- [检测原理](#检测原理)
- [判定口径](#判定口径)
- [实测表现](#实测表现)
- [快速开始](#快速开始)
- [接口](#接口)
- [配置项](#配置项)
- [目录结构](#目录结构)
- [数据与模型](#数据与模型)
- [安全设计](#安全设计)
- [性能与容量](#性能与容量)
- [已知局限](#已知局限)
- [合规与正确使用](#合规与正确使用)
- [文档与 Wiki](#文档与-wiki)
- [许可](#许可)
- [引用与联系](#引用与联系)

## 项目定位

中文长文的 AIGC 判定有两个现实困难：

1. **单一分类器不稳。** 只做「像不像 AI」的二分类，遇到学生改写、翻译腔、模板化写作会大量误判，短文本尤甚。
2. **阈值不能一刀切。** 100 字的摘要和 8000 字的论文，可用信息量差两个数量级，同一个分数线必然在某一端失效。

E-AIGC 把「像 AI」拆成三个可解释的轴，再按文本长度决定判定线。它解决的是**复核排序**问题：把最值得人看的段落排到前面，而不是代替人下结论。

明确不做的事：不判断具体模型、不判断抄袭、不给出处分建议、不提供「规避检测」的改写功能。

## 功能一览

| 能力 | 说明 |
| --- | --- |
| 三轴融合 | 监督分类器（A）+ 结构文风（B）+ 困惑度（C），校准后融合为 0–100 |
| 长度分档 | 按中文字符数选阈值：88 / 84 / 70 / 46，控制各档误报 |
| 章节定位 | 小标题、`第X章`、`一、`、`1.` 等切章，输出每章得分与证据码 |
| 句级扫描 | 逐句疑似度、高 / 中 / 低三档、分布直方图 |
| 报告 | 三页 A4，正文标注、证据表、报告编号；AES-256，打开免密、编辑需密码 |
| 平台 | 验证码登录、上传 / 粘贴、队列与重试、报告 5 秒刷新、工单、后台、审计 |
| 可降级 | 缺分类器退回 B+C，缺 LM 退回 A+B，都没有则纯文风 |
| 安全 | Token 鉴权、HMAC 验证码、最小权限数据库、SSRF 防护、CSP、审计日志 |

| 创建任务 | 检测报告 |
| --- | --- |
| ![创建任务](site/docs/assets/02-create-task.png) | ![检测报告](site/docs/assets/03-report.png) |

## 检测原理

| 轴 | 回答的问题 | 实现 |
| --- | --- | --- |
| **A 监督判别** | 局部片段像不像模型写的 | `zhv2` 分类器，480 字窗口 / 240 字步长滑窗，取稳健均值 |
| **B 结构与文风** | 文本是否「过于规整」 | 模板句、连接词、枚举、句长变异、词汇多样性、自我重复等数十维特征 |
| **C 困惑度** | 语言模型眼中是否「过于可预测」 | Qwen2.5-0.5B 句级 PPL，取低分位而不是均值 |

三轴经校准模型融合，再由策略层按长度给阈值。完整推导、公式与调参入口见 Wiki：

- [检测原理总览](https://github.com/Asnakemood/eaigc/wiki/Principles)
- [三轴融合](https://github.com/Asnakemood/eaigc/wiki/Three-Axis)
- [长度分档阈值](https://github.com/Asnakemood/eaigc/wiki/Thresholds)
- [章节与句级定位](https://github.com/Asnakemood/eaigc/wiki/Localization)

## 判定口径

策略文件：`engine/core_v2/model_policy.json`（`eaigc-policy-v1.4`）。

| 文本长度（中文字符） | 判定线 | 适用 |
| --- | --- | --- |
| 0–100 | 88 | 摘要、短片段，只作提示 |
| 100–300 | 84 | 短作业、段落 |
| 300–800 | 70 | 课程论文、书评 |
| ≥ 800 | 46 | 学位论文、报告（主场景） |

- `score ≥ max(阈值 + 16, 60)` → **A 高度疑似**
- `score ≥ 阈值` → **U 不确定，建议人工复核**
- 其余 → **H 倾向人工写作**

同一段文字截短后分数不变但阈值升高，结论可能从 A 变 U——这是有意设计：短文本不该给强结论。

## 实测表现

以下为项目自建评测集结果，**不是第三方基准**，换语料会变：

| 场景 | 样本量 | 阈值 | 召回 TPR | 人类误报 FPR |
| --- | --- | --- | --- | --- |
| 长文（≥800 字） | 2,738 | 46 | 98.8% | 4.2% |
| 长文中的人工改写稿 | 300 | 46 | 96.7% | — |
| 300–800 字真实片段 | 600 | 70 | 95.0% | 7.0% |
| 100–300 字 | 19,863 | 84 | 87.9% | 12.5% |
| 0–100 字 | 1,006 | 88 | 82.6% | 17.1% |

早期 2 万样本版（v2.3，句级）文档级 AUC 0.923、ECE 0.07%。长文提升主要来自三轴融合与长度分档，而不是换更大的模型。

## 快速开始

### 方式一：只跑引擎

```bash
git clone https://github.com/Asnakemood/eaigc.git
cd eaigc/engine

python3.12 -m venv venv
./venv/bin/pip install torch --index-url https://download.pytorch.org/whl/cpu
./venv/bin/pip install -r ../requirements.txt
./venv/bin/playwright install chromium
./venv/bin/playwright install-deps chromium   # Debian/Ubuntu

# 分类器权重（391MB + 477MB，自动合并校验）
./scripts/get_models.sh

# 可选：PPL 轴（不装则 C 轴自动缺席）
huggingface-cli download Qwen/Qwen2.5-0.5B --local-dir data/lm05

export EAIGC_ENGINE_TOKEN='change-me'
export EAIGC_MODELS_DIR="$PWD/models"
export EAIGC_LM_DIR="$PWD/data/lm05"
./venv/bin/uvicorn eaigc_api:app --host 127.0.0.1 --port 8100 --workers 1
```

健康检查与一次检测：

```bash
curl -s -H "X-Engine-Token: change-me" localhost:8100/health | python3 -m json.tool

curl -s localhost:8100/ \
  -H "X-Engine-Token: change-me" \
  -H 'Content-Type: application/json' \
  -d '{"title":"样例","text":"……正文……"}' \
  | python3 -c "import sys,json; d=json.load(sys.stdin); print(d['rate'], d['report']['document']['label'])"
```

### 方式二：跑完整平台

```bash
mysql -uroot -e "CREATE DATABASE eaigc DEFAULT CHARSET utf8mb4;"
mysql -uroot eaigc < site/schema.sql
cp site/.env.example site/.env      # 填 DB / SMTP / 管理员 / 引擎地址
```

Web 根指向 `site/`，按 `site/docs/nginx.conf.example` 禁止 `uploads/`、`logs/`、`.env` 直接访问，只放行 `index.php`、`console.php` 执行 PHP。加 cron：

```cron
* * * * * php /path/to/site/console.php cron
```

用 `ADMIN_EMAILS` 里的邮箱登录，自动获得管理员权限。

### 方式三：一键部署（宝塔 / LNMP）

```bash
cd deploy
DOMAIN=eaigc.example.com \
ADMIN_EMAIL=you@example.com \
SMTP_USER=you@qq.com SMTP_PASS='邮箱授权码' \
GEETEST_ID=xxx GEETEST_KEY=xxx \
MYSQL_ROOT_PASS='数据库root密码' \
bash deploy.sh
```

脚本只新增本域名自己的目录与 vhost，不动同机其他站点；凭据全部由环境变量注入，仓库不含真实密钥。

## 接口

### `POST /` 同步检测

```bash
curl -s http://127.0.0.1:8100/ \
  -H "X-Engine-Token: change-me" \
  -H 'Content-Type: application/json' \
  -d '{"task_code":"WJ261206A1B2C3","title":"样例","author":"匿名","text":"……正文……","consent":true}'
```

```json
{
  "status": "done",
  "rate": 37.2,
  "report": {
    "document": {
      "score": 37.2, "label": "H", "verdict": "human",
      "policy": { "band": "800-inf", "threshold": 46.0 },
      "axis_a": 21.4, "axis_b": 44.8, "axis_ppl": 0.31
    },
    "segments": [ { "seq": 1, "name": "引言", "rate": 39.7, "evidence": ["uniform_style"] } ],
    "sentences": [ { "seq": 1, "text": "……", "p": 12.3, "band": "低" } ],
    "distribution": { "total": 42, "mean": 18.4, "high_ratio": 0.0 }
  }
}
```

### 其他端点

| 端点 | 作用 |
| --- | --- |
| `GET /health` | 模型与内核加载状态（`clf_available`、`learner_available`） |
| `POST /report/pdf` | 生成三页 A4 加密报告 |
| `POST /query` | 同步引擎固定返回不支持 |

完整字段、错误码与平台对接契约见 [docs/api.md](docs/api.md) 与 [site/docs/detect-api.md](site/docs/detect-api.md)。

## 配置项

### 引擎

| 变量 | 默认 | 说明 |
| --- | --- | --- |
| `EAIGC_ENGINE_TOKEN` | 空 | 请求 Token；生产必须设置 |
| `EAIGC_PROFILE` | `balanced` | `balanced` / `structure` / `likelihood` |
| `EAIGC_MODELS_DIR` | `engine/models` | 分类器目录（含 `zhv2/`、`env2/`） |
| `EAIGC_LM_DIR` | `engine/data/lm05` | Qwen2.5-0.5B 目录，缺失则关闭 C 轴 |
| `EAIGC_LM_THREADS` | `4` | torch CPU 线程数 |
| `EAIGC_REF_CORPUS` | `engine/corpus` | 参考语料目录，`os.pathsep` 分隔 |
| `EAIGC_V27` | `1` | 三轴校准开关 |
| `EAIGC_V30` | `0` | v3.0 实验模型开关 |
| `EAIGC_CHAPTER_FALLBACK` | `1` | 通用标题切章开关 |

### 平台

`APP_KEY`、`DB_*`、`SMTP_*`、`ADMIN_EMAILS`、`GEETEST_*`、`DETECT_API_URL`、`DETECT_API_KEY`，逐项说明见 `site/.env.example` 与 [docs/deploy.md](docs/deploy.md)。

## 目录结构

```
eaigc/
├── engine/                  # 检测引擎
│   ├── eaigc_api.py         # FastAPI：检测 / 报告 / 健康检查
│   ├── core_v2/             # Core v1.4：特征、融合、策略、句级扫描
│   ├── report_v2.py         # 三页 A4 报告（Jinja2 → Chromium → AES-256）
│   ├── legacy/              # v1 六信号引擎（参考实现）
│   └── scripts/             # 模型下载 / 分片合并
├── site/                    # 检测平台（Web 端，单文件应用）
│   ├── index.php            # 首页
│   ├── console.php          # 控制台 + 后台（?p= 路由）
│   ├── schema.sql           # 7 张表
│   └── docs/                # Nginx / 接口契约 / 加固清单 / 截图
├── data/                    # 数据集（79,496 条，约 40MB，CC BY-SA 4.0）
├── deploy/                  # 一键部署脚本
├── docs/                    # 架构、算法、API、部署、合规、FAQ
├── requirements.txt
└── LICENSE                  # MIT
```

## 数据与模型

### 数据（已在仓库内）

`data/` 共 20 个文件、79,496 条样本，约 40MB：

| 文件 | 规模 |
| --- | --- |
| `samples.jsonl` | 20,900 条文档级 |
| `short_ds.jsonl` | 20,869 条短文本 |
| `long_ds.jsonl` | 2,738 篇长文 |
| `sent2_ds.jsonl` / `sent3_ds.jsonl` | 20,000 / 14,989 句 |
| 其余 | 特征、轴值、校准分数 |

字段、sha256、来源与已知偏差见 [data/README.md](data/README.md)。数据许可为 **CC BY-SA 4.0**，与代码的 MIT 分开。

### 模型（独立仓库）

GitHub 单文件上限 100MB、Gitee 个人版单文件 50MB / 单仓库 500MB，870MB 权重无法单文件入库，因此按 40MiB 分片并双端托管：

| 仓库 | 内容 | 体积 |
| --- | --- | --- |
| [eaigc-model-zhv2](https://github.com/Asnakemood/eaigc-model-zhv2) | 中文 A 轴（chinese-roberta-wwm-ext） | 391MB / 10 片 |
| [eaigc-model-env2](https://github.com/Asnakemood/eaigc-model-env2) | 英文 / 通用（roberta-base） | 477MB / 12 片 |

```bash
cd engine && ./scripts/get_models.sh          # 克隆 + 合并 + sha256 校验
```

Qwen2.5-0.5B（约 988MB）是第三方基座，超出单仓限制，按需从 HuggingFace 拉取；不装时引擎仍可运行，只是没有 C 轴。

## 安全设计

- 引擎只监听 `127.0.0.1`，固定 Token；站点侧地址只由 `.env` 提供，不接受用户输入（防 SSRF）。
- 验证码只存 HMAC，带过期、尝试次数与邮箱 / IP 双维度限频。
- 上传文件随机命名、落在 Web 根外、按扩展名白名单解析。
- 数据库用最小权限账号；所有 SQL 走 PDO 预处理；输出统一转义。
- 报告 PDF 为 AES-256，用户免密查看、编辑需密码，密码不回显。
- 后台操作写 `admin_logs`；CSP / X-Frame-Options / nosniff 默认开启。
- `.env`、证书、SMTP 授权码、极验密钥均不入库。

## 性能与容量

- 4 核 8GB 无 GPU 可运行；分类器常驻约 1.6GB，Qwen2.5-0.5B 约 1.5GB。
- 单篇 3000 字通常数秒；开启句级 PPL 后变慢，句数越多越慢。
- 文档级结果缓存 30 分钟 / 12 条，PDF 缓存 1 小时 / 6 份。
- `--workers 1` 时请求串行进模型，靠站点排队；多实例需自行负载均衡。

## 已知局限

- **不能作为处分依据。** 分是统计信号，不是「AI 写作」的证据。
- **会漏人工改写。** 逐句重写、口语化改写、混合写作的召回下降；长文阈值已含对抗改写校准，仍非万能。
- **学科偏差。** 公式、代码、参考文献多的文本偏低；议论文、讲义等规整文体偏高。
- **短文本不稳。** ≤100 字误报约 17%，只作提示。
- **AI 侧覆盖不足。** 训练语料以 ChatGPT 为主，对新一代模型与中文网络语料覆盖有限。

## 合规与正确使用

- 检测结果只用于**人工复核排序**，处分、通报、撤稿必须走完整调查与申辩程序。
- 部署方是个人信息处理者：需告知、最小必要、限期留存、注销即删。
- 用于中学场景需学校与监护人同意，不向学生公开「AI 嫌疑分」。
- 禁止用于无告知批量监控、商业「AI 鉴定」背书、规避检测工具。

完整条款见 [docs/compliance.md](docs/compliance.md)。

## 文档与 Wiki

| 文档 | 内容 |
| --- | --- |
| [docs/architecture.md](docs/architecture.md) | 系统架构、数据流、安全边界 |
| [docs/algorithm.md](docs/algorithm.md) | 特征、融合、校准、阈值、评测方法 |
| [docs/api.md](docs/api.md) | 引擎 API 与平台契约 |
| [docs/deploy.md](docs/deploy.md) | 生产部署、升级、故障排查 |
| [docs/compliance.md](docs/compliance.md) | 合规、伦理、免责 |
| [docs/faq.md](docs/faq.md) | 常见问题 |
| [CONTRIBUTING.md](CONTRIBUTING.md) | 贡献指南、模型改动评测要求、数据红线 |
| [SECURITY.md](SECURITY.md) | 漏洞报告渠道与支持范围 |
| [CITATION.cff](CITATION.cff) | 引用元数据（GitHub / Zenodo 可识别） |
| [Wiki](https://github.com/Asnakemood/eaigc/wiki) | 原理专题：三轴、阈值、定位、数据、报告 |

## 许可

代码采用 **[MIT](LICENSE)**：可自由使用、修改、分发、商用与私有部署，保留版权与许可声明即可。

以下资产不适用 MIT：

- 模型权重：Apache-2.0（`yuchuantian/AIGC_detector_*`、Qwen2.5-0.5B）；
- 数据集：CC BY-SA 4.0（见 [data/LICENSE-DATA.md](data/LICENSE-DATA.md)）。

详见 [NOTICE.md](NOTICE.md)。

## 引用与联系

```text
Asnakemood. E-AIGC: 中文论文 AIGC 检测引擎与平台. 2026.
https://github.com/Asnakemood/eaigc
```

引用元数据见 [CITATION.cff](CITATION.cff)。

- 问题与建议：[GitHub Issues](https://github.com/Asnakemood/eaigc/issues)（或 [Gitee Issues](https://gitee.com/asnakemood/eaigc/issues) 镜像）
- 安全漏洞：请勿公开提交，走仓库主页邮箱
- 商用与定制：可直接使用（MIT），无需另行授权；如需技术支持可在 Issue 留言

Copyright © 2026 Asnakemood
