# 架构说明

## 1. 总体结构

系统分为「平台」与「引擎」两个进程，通过内网 HTTP + 固定 Token 通信。这样拆分的理由：

- PHP 侧只做业务与权限，不碰模型，避免 PHP 进程加载 torch；
- 引擎只监听回环地址，升级模型不影响站点；
- 站点被攻破也拿不到引擎的任意代码执行能力，引擎被攻破也拿不到数据库。

```
浏览器 ──TLS──▶ Nginx ──▶ PHP-FPM (site/index.php, console.php) ──▶ MySQL
                                   │
                                   │ POST /  POST /report/pdf  (Bearer Token)
                                   ▼
                          FastAPI (engine/eaigc_api.py, 127.0.0.1:8100)
                                   │
                     ┌─────────────┼──────────────┐
                     ▼             ▼              ▼
                CoreV2 内核    报告渲染        模型资产
              (三轴融合/策略)  (Chromium)   zhv2/env2/Qwen2.5-0.5B
```

## 2. 平台层（PHP 单文件）

### 2.1 入口

- `site/index.php`：首页、功能介绍、定价、FAQ、联系页；带轻量路由与模板。
- `site/console.php`：登录后的全部功能，`?p=` 路由：

| 路由 | 作用 |
| --- | --- |
| `login` / `sendcode` / `logout` | 邮箱验证码登录、发码、退出 |
| `complete` | 首次登录补全昵称 / 头像 / 简介 |
| `create` | 创建检测任务（上传或粘贴 + 极验） |
| `tasks` / `report` / `pdf` | 任务列表、报告页、报告 PDF |
| `tickets` / `ticket` | 工单列表与详情 |
| `settings` / `avatar` | 个人设置、头像读取 |
| `admin*` | 管理后台：概览、用户、任务、报告、工单、审计日志 |

### 2.2 数据模型

`site/schema.sql` 共 7 张表：

- `users`：邮箱唯一，角色 `user/admin`，资料完整度、数据授权快照。
- `email_codes`：只存 HMAC，不存明文验证码；含用途、过期、尝试次数。
- `tasks`：任务编码、原文、状态、分数、`report_json`、PDF 编辑密码、引擎外部 ID。
- `tickets` / `ticket_messages`：工单与对话。
- `login_attempts`：发码 / 校验 / 工单限频。
- `admin_logs`：管理员操作审计（谁、对什么、何时、IP）。

### 2.3 任务流转

```
pending ──cron 提交──▶ processing ──引擎返回──▶ done
   │                        │
   └──── 引擎不可用 ────────┴──▶ failed（可重试）
```

- 创建任务后立即返回任务页（`fastcgi_finish_request`），前端 5 秒轮询刷新。
- `php console.php cron` 每分钟执行：补交 `pending`、轮询 `processing`、清理过期验证码。
- 引擎未配置时任务保持 `pending`，管理员可在后台人工录入结果。

### 2.4 安全基线

- `.env` 存密钥，Web 根禁止访问 `.env`、`uploads/`、`logs/`、`docs/`。
- 验证码 HMAC + 过期 + 尝试次数 + 双维度限频（邮箱、IP）。
- 上传文件随机命名、落在 Web 根外、按扩展名白名单解析。
- 报告 PDF：AES-256，用户免密打开、编辑需 `report_pass`；用户端不回显密码。
- 所有 SQL 走 PDO 预处理；输出统一 `e()` 转义；CSP / X-Frame-Options / nosniff。
- 后台操作写 `admin_logs`，IP 与目标对象可追溯。

## 3. 引擎层（Python）

### 3.1 模块

| 文件 | 职责 |
| --- | --- |
| `eaigc_api.py` | FastAPI 路由、Token 鉴权、结果组装、缓存（30 分钟 / 12 条） |
| `core_v2/engine.py` | 文档分析主流程：分章、三轴融合、策略判定、证据码 |
| `core_v2/features.py` | 文风与结构特征、参考统计量、线性打分 |
| `core_v2/learned.py` | 特征 → 概率的学习器（线性 / 堆叠两种模式） |
| `core_v2/tri_axis.py` | 三轴校准（等距插值）与融合 |
| `core_v2/sent_ppl.py` | Qwen2.5 句级困惑度特征 |
| `core_v2/sentence_scan.py` | 句级疑似度与高 / 中 / 低档位 |
| `core_v2/policy.py` | 长度分档阈值与 `H/U/A` 判定 |
| `report_v2.py` | 三页 A4 报告：Jinja2 → Chromium → pikepdf |
| `legacy/` | v1 六信号引擎，保留用于对照与回归 |

### 3.2 并发与缓存

- `uvicorn --workers 1`：模型只加载一份，避免多进程抢内存；CPU 4 核可跑。
- 文档级结果按 `sha256(profile + 文本)` 缓存 30 分钟，最多 12 条。
- PDF 按 `sha256(密码 + 报告 JSON)` 缓存 1 小时，最多 6 份。
- 模型懒加载：首次请求或启动预热时载入；加载失败不影响进程存活，`/health` 返回 `degraded`。

## 4. 部署拓扑

单机即可：Nginx + PHP-FPM + MySQL + 引擎 + cron。4 核 8GB 无 GPU 可运行；开启 PPL 轴建议 8GB 以上，Qwen2.5-0.5B 常驻约 1.5GB。

如需横向扩展：站点可多机 + 共享 MySQL；引擎无状态，可多实例，前面加内网负载均衡，但每个实例都会各自加载模型。
