# E-AIGC · 中文论文 AIGC 检测引擎与检测平台

面向中文（兼顾英文）长文本的 **AI 生成内容参与度检测** 系统：三轴融合打分、按文本长度自适应的判定阈值、章节 / 句级定位，以及可交付的三页 A4 检测报告。

仓库同时包含两部分：

- **检测引擎**：Python + FastAPI，Core v1.4 内核（监督分类器 + 结构文风 + 困惑度三轴），CPU 即可运行。
- **检测平台**：PHP 8.2 + MySQL 8.0 单文件应用（`index.php` / `console.php`），含邮箱验证码登录、任务队列、报告下载、工单、管理后台、审计与限频。

> 本项目的定位是 **辅助审阅工具**，不是学术不端认定系统。任何检测结论都必须由人来复核，详见 [docs/compliance.md](docs/compliance.md)。

![首页](site/docs/assets/01-home.png)

## 目录

- [它解决什么问题](#它解决什么问题)
- [核心能力](#核心能力)
- [判定口径](#判定口径)
- [实测指标](#实测指标)
- [系统架构](#系统架构)
- [快速开始](#快速开始)
- [引擎接口](#引擎接口)
- [目录结构](#目录结构)
- [模型与数据](#模型与数据)
- [局限与正确用法](#局限与正确用法)
- [许可](#许可)

## 它解决什么问题

中文长文的 AIGC 判定有两个现实困难：

1. **单一分类器不稳。** 只做「像不像 AI」的二分类，遇到学生改写、翻译腔、模板化写作时会大量误判；短文本尤甚。
2. **阈值不能一刀切。** 100 字的摘要和 8000 字的论文，可用信息量差两个数量级，同一个分数线必然在某一端失效。

E-AIGC 的做法是把「像 AI」拆成三个可解释的轴，再按长度分档决定判定线：

| 轴 | 含义 | 实现 |
| --- | --- | --- |
| **A 监督判别** | 局部片段像不像模型生成 | `zhv2` / `env2` 分类器，480 字窗口、240 字步长滑窗 |
| **B 结构与文风** | 文本是否具备 AI 的「规整性」 | 模板句密度、连接词、枚举、句长变异、词汇多样性、自我重复等数十维特征 |
| **C 困惑度** | 语言模型眼中的「可预测程度」 | Qwen2.5-0.5B 句级 PPL 抽样，低困惑度段落加权 |

三轴经校准模型融合为 0–100 分，再由**长度分档策略层**给出 `H`（人工）/ `U`（不确定）/ `A`（高度疑似）三档结论。

## 核心能力

- **三轴融合打分**：A/B/C 三轴 + 长度分档阈值，分数与判定口径统一（避免内核标签与平台结论打架）。
- **章节级定位**：按小标题 / 段落切章，输出每章得分、证据码（模板句、枚举、自我重复、口语标记、事实密度等）。
- **句级扫描**：句级模型输出每句疑似度与分布直方图，定位到「哪几句可疑」。
- **三页 A4 报告**：Jinja2 + Chromium 渲染，正文标注、分布图、证据表、报告编号；PDF 用 AES-256 加密，**打开免密、编辑需密码**。
- **完整平台**：验证码登录、上传 / 粘贴、队列与重试、报告页 5 秒自动刷新、工单、用户管理、管理员审计、限频。
- **可降级运行**：没有 GPU、没有分类器权重时，A 轴自动退化为 B 轴，引擎仍可出分（精度下降，见 `engine/README`）。
- **安全基线**：`.env` 密钥、HMAC 存储验证码、最小权限数据库账号、上传目录在 Web 根外、CSP、后台审计、接口 Token、SSRF 防护。

| 创建任务 | 检测报告 |
| --- | --- |
| ![创建任务](site/docs/assets/02-create-task.png) | ![检测报告](site/docs/assets/03-report.png) |

## 判定口径

策略文件：`engine/core_v2/model_policy.json`（`eaigc-policy-v1.4`）。按**中文字符数**分档取阈值：

| 文本长度（字） | 判定线 | 说明 |
| --- | --- | --- |
| 0–100 | 88 | 信息量太少，只作提示，不单独下结论 |
| 100–300 | 84 | 摘要 / 短片段 |
| 300–800 | 70 | 课程作业、短书评 |
| ≥ 800 | 46 | 论文、报告等长文（主场景） |

- 分数 ≥ 判定线 + 16（且 ≥ 60）→ `A` 高度疑似 AI
- 分数 ≥ 判定线 → `U` 不确定，建议人工复核
- 低于判定线 → `H` 倾向人工写作

## 实测指标

以下数字来自项目自建评测集（人工 / 机器配对语料 + 长文 + 对抗改写），**不是**第三方基准，换语料会变：

| 场景 | 样本量 | 阈值 | 召回 TPR | 人类误报 FPR |
| --- | --- | --- | --- | --- |
| 长文（≥800 字） | 2,738 | 46 | 98.8% | 4.2% |
| 长文中的「人工改写稿」 | 300 | 46 | 96.7% | — |
| 300–800 字真实片段 | 600 | 70 | 95.0% | 7.0% |
| 100–300 字 | 19,863 | 84 | 87.9% | 12.5% |
| 0–100 字 | 1,006 | 88 | 82.6% | 17.1% |

早期 2 万样本版（v2.3，句级）文档级 AUC 0.923、ECE 0.07%。长文场景的提升主要来自三轴融合与长度分档，而不是单纯换更大的模型。

## 系统架构

```
                 ┌─────────────────────────────┐
  浏览器  ──────▶ │  Nginx + PHP 8.2            │
                 │  index.php   首页 / 营销页   │
                 │  console.php 控制台 + 后台   │
                 │  MySQL 8.0（7 表）           │
                 └──────────┬──────────────────┘
                            │ HTTP + Bearer Token
                            │ POST /（同步检测）
                            │ POST /report/pdf
                 ┌──────────▼──────────────────┐
                 │  FastAPI 检测引擎            │
                 │  eaigc_api.py               │
                 │   ├─ CoreV2 三轴融合         │
                 │   ├─ Policy 长度分档         │
                 │   ├─ 章节 / 句级定位         │
                 │   └─ 报告渲染（Chromium）    │
                 └──────────┬──────────────────┘
                            │
        ┌───────────────────┼────────────────────┐
        ▼                   ▼                    ▼
  zhv2 / env2        model_v29 + 特征        Qwen2.5-0.5B
  (A 轴分类器)        (B 轴 + 融合校准)        (C 轴 PPL)
```

站点侧只允许访问 `.env` 中配置的引擎地址，不接受用户输入 URL（防 SSRF）；引擎只监听 `127.0.0.1`，用固定 Token 鉴权。

## 快速开始

### 1. 引擎（Python 3.12）

```bash
cd engine
python3.12 -m venv venv
./venv/bin/pip install torch --index-url https://download.pytorch.org/whl/cpu
./venv/bin/pip install -r ../requirements.txt
./venv/bin/playwright install chromium && ./venv/bin/playwright install-deps chromium
```

分类器权重（zhv2 + env2，约 870MB）已完整托管到两个模型仓库，用脚本一键克隆、合并、校验：

```bash
./scripts/get_models.sh            # 默认装到 engine/models
./scripts/get_models.sh /path/to/models
```

等价于手工执行：

```bash
git clone --depth 1 https://gitee.com/asnakemood/eaigc-model-zhv2.git
git clone --depth 1 https://gitee.com/asnakemood/eaigc-model-env2.git
./eaigc-model-zhv2/install.sh models
./eaigc-model-env2/install.sh models
```

也可以从 HuggingFace 原始仓库拉取（二选一）：

```bash
./venv/bin/python scripts/fetch_models.py models
```

PPL 轴需要 Qwen2.5-0.5B（可选）：

```bash
huggingface-cli download Qwen/Qwen2.5-0.5B --local-dir data/lm05
```

启动：

```bash
export EAIGC_ENGINE_TOKEN='change-me'
export EAIGC_LM_DIR="$PWD/data/lm05"
export EAIGC_MODELS_DIR="$PWD/models"
./venv/bin/uvicorn eaigc_api:app --host 127.0.0.1 --port 8100 --workers 1
curl -s localhost:8100/health | python3 -m json.tool
```

### 2. 平台（PHP 8.2 + MySQL 8.0）

```bash
mysql -uroot -e "CREATE DATABASE eaigc DEFAULT CHARSET utf8mb4;"
mysql -uroot eaigc < site/schema.sql
cp site/.env.example site/.env   # 填 DB / SMTP / 极验 / 引擎地址与 Token
```

Web 根指向 `site/`，按 `site/docs/nginx.conf.example` 禁止 `uploads/`、`logs/`、`.env` 被直接访问，只放行 `index.php`、`console.php` 执行 PHP。加一条 cron：

```cron
* * * * * php /path/to/site/console.php cron
```

### 3. 一键部署（宝塔 / LNMP，可选）

```bash
cd deploy
DOMAIN=eaigc.example.com \
ADMIN_EMAIL=you@example.com \
SMTP_USER=you@qq.com SMTP_PASS='授权码' \
GEETEST_ID=xxx GEETEST_KEY=xxx \
MYSQL_ROOT_PASS='数据库root密码' \
bash deploy.sh
```

脚本只新增本域名自己的站点目录与 vhost，不动同机其他站点；证书、SMTP、极验等凭据全部由环境变量注入，仓库内不含任何真实密钥。

## 引擎接口

`POST /` 同步检测（`X-Engine-Token` 或 `Authorization: Bearer`）：

```bash
curl -s http://127.0.0.1:8100/ \
  -H "X-Engine-Token: change-me" \
  -H 'Content-Type: application/json' \
  -d '{"task_code":"WJ261206A1B2C3","title":"样例","author":"匿名","text":"……正文……"}'
```

```json
{
  "status": "done",
  "rate": 37.2,
  "report": {
    "document": { "score": 37.2, "label": "H", "verdict": "human",
                  "policy": { "band": "800-inf", "threshold": 46.0 },
                  "axis_a": 21.4, "axis_b": 44.8, "axis_ppl": 0.31 },
    "segments": [ { "seq": 1, "name": "开篇", "score": 39.7, "evidence": ["uniform_style"] } ],
    "sentences": [ { "seq": 1, "text": "……", "p": 12.3, "band": "低" } ],
    "distribution": { "buckets": [], "mean": 18.4, "high_ratio": 0.0 }
  }
}
```

- `GET /health`：模型与内核加载状态
- `POST /report/pdf`：生成加密 PDF 报告（`task_code/title/author/report/text/password`）
- 完整契约见 [site/docs/detect-api.md](site/docs/detect-api.md) 与 [docs/api.md](docs/api.md)

## 目录结构

```
eaigc/
├── engine/                  # 检测引擎
│   ├── eaigc_api.py         # FastAPI 服务：检测 / 报告 / 健康检查
│   ├── core_v2/             # Core v1.4 内核（特征、融合、策略、句级扫描）
│   ├── report_v2.py         # 三页 A4 报告（Jinja2 → Chromium → AES-256）
│   ├── legacy/              # v1 六信号引擎（历史实现，保留参考）
│   └── scripts/fetch_models.py
├── site/                    # PHP 平台（单文件应用）
│   ├── index.php            # 首页 / 文档 / 定价 / 联系
│   ├── console.php          # 控制台 + 管理后台（?p= 路由）
│   ├── schema.sql           # 7 张表
│   └── docs/                # Nginx 示例、接口契约、加固清单、截图
├── data/                    # 数据集（20,900 文档 + 20,869 短文本 + 2,738 长文 + 20,000 句级）
├── deploy/                  # 一键部署脚本
├── docs/                    # 架构、算法、API、部署、合规、FAQ
└── requirements.txt
```

## 模型与数据

| 资产 | 是否入库 | 说明 |
| --- | --- | --- |
| 代码、特征权重、策略文件 | ✅ | `core_v2/model_v*.json` 均为小型 JSON，可直接审查 |
| `zhv2` / `env2` 分类器 | ✅ 分片镜像 | 完整权重在 [eaigc-model-zhv2](https://gitee.com/asnakemood/eaigc-model-zhv2)（391MB / 10 片）与 [eaigc-model-env2](https://gitee.com/asnakemood/eaigc-model-env2)（477MB / 12 片），`scripts/get_models.sh` 一键合并校验 |
| Qwen2.5-0.5B | ❌ | Apache-2.0，用于 PPL 轴，可选；954MB 超出 Gitee 单仓限制，按下方命令从 HuggingFace 拉取 |
| 训练 / 评测数据集 | ✅ | `data/` 共 79,496 条、约 40MB，CC BY-SA 4.0，见 [data/README.md](data/README.md) |

引擎在缺少 A/C 轴时自动降级，仍可用 B 轴出分；`/health` 会显示 `clf_available`、`learner_available`，便于判断当前处于哪种模式。

## 局限与正确用法

- **不能作为处分依据。** 检测分是统计信号，不是「AI 写作」的证据；误报在中短文本、翻译稿、模板化写作上明显更高。
- **会漏「人工改写」。** 对逐句重写、口语化改写、混合写作，召回下降；长文阈值 46 已包含对抗改写校准，但仍非万能。
- **学科偏差。** 理工公式、代码、参考文献多、句长短的文本分数偏低；议论文、教学讲义等规整文体分数偏高。
- **不做作者归属。** 只估计「AI 参与度」，不判断具体模型、不判断抄袭。
- **数据合规。** 平台默认仅在用户勾选同意时留存样本文本；生产部署请按本校 / 本单位规定处理个人信息与论文原文。

正确用法：把分数当「复核优先级」，把章节 / 句级定位当「提问提纲」，最终结论由教师或编辑结合写作过程（草稿、批注、答辩）判断。

## 许可

本项目采用 **[CC BY-NC-SA 4.0](LICENSE)**（署名—非商业性使用—相同方式共享 4.0 国际）：

- **必须署名**：任何使用、复制、修改、分发都需保留作者署名与本仓库地址。
- **禁止商业使用**：不得用于收费检测服务、商业产品、商业培训等以营利为目的的场景。
- **限制二创**：允许修改与再分发，但衍生作品必须以相同许可发布，且不得移除署名与许可声明。

商业授权（含私有部署、SaaS、集成进商业产品）需单独书面许可，见 [NOTICE.md](NOTICE.md)。

Copyright © 2026 Asnakemood · https://gitee.com/asnakemood
