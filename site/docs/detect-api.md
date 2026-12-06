# 检测引擎接口契约

平台通过 `.env` 中的 `DETECT_API_URL` / `DETECT_API_KEY` 对接 AIGC 检测引擎。
未配置时任务保持「排队中」，可由管理后台人工录入结果；配置后由 `php index.php cron`（crontab 每分钟）自动补交与轮询。

## 1. 提交任务

```
POST {DETECT_API_URL}
Authorization: Bearer {DETECT_API_KEY}
Content-Type: application/json

{
  "task_code": "WJ261129A1B2C3D4E5",
  "title": "论文标题",
  "author": "作者姓名",
  "text": "论文正文（≤30000 字符，不含空白）",
  "consent": true          // 用户是否同意数据用于改进算法；false 时引擎侧不得留存样本
}
```

### 响应 A · 同步出结果

```json
{ "status": "done", "rate": 23.5, "report": { "segments": [ { "text": "段落原文", "rate": 78.2, "label": "高度疑似" } ] } }
```

### 响应 B · 异步受理

```json
{ "status": "processing", "external_id": "engine-task-001" }
```

## 2. 查询结果（异步模式）

```
POST {DETECT_API_URL}/query
Authorization: Bearer {DETECT_API_KEY}

{ "external_id": "engine-task-001" }
```

响应：

```json
{ "status": "processing" }
{ "status": "done", "rate": 23.5, "report": { ... } }
{ "status": "failed" }
```

## 3. 约束

- `rate` 取值 0–100，平台侧会再次夹取并保留两位小数。
- `report` 为任意 JSON（深度 ≤32，序列化后 ≤2MB）；如含 `segments` 数组，用户端报告页会渲染分段分析（每段 `text`/`rate`/`label`）。
- 平台调用超时：连接 5s、总 60s；不跟随重定向；仅接受 HTTP 200。
- 引擎地址由运维写入 `.env`，不接受任何用户输入（防 SSRF）。