# 接口文档

## 1. 引擎 API（FastAPI）

Base：`http://127.0.0.1:8100`（仅回环）。除 `/health` 外都需要 Token：

- `X-Engine-Token: <EAIGC_ENGINE_TOKEN>`
- 或 `Authorization: Bearer <EAIGC_ENGINE_TOKEN>`

若未设置 `EAIGC_ENGINE_TOKEN`，引擎不校验（仅建议本机调试使用）。

### 1.1 GET /health

```json
{
  "status": "ok",
  "version": "eaigc-core-1.4",
  "profile": "balanced",
  "engine_loaded": true,
  "load_error": null,
  "lm_dir": "/srv/eaigc-engine/data/lm05",
  "models_dir": "/srv/eaigc-engine/models",
  "clf_available": true,
  "learner_available": true
}
```

`status` 为 `degraded` 时看 `load_error`；`clf_available=false` 说明 A 轴未加载，分数只来自 B/C 轴。

### 1.2 POST /

请求：

| 字段 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| `task_code` | string ≤40 | 否 | 平台任务号，用于报告编号 |
| `title` | string ≤200 | 否 | 标题 |
| `author` | string ≤80 | 否 | 作者 |
| `text` | string 1–60000 | 是 | 正文，平台侧先截到 3 万字 |
| `consent` | bool | 否 | 是否同意留存样本；`false` 时不得落盘 |

响应：

```json
{
  "status": "done",
  "rate": 37.2,
  "report": {
    "engine": "eaigc-core-1.4",
    "model_version": "v2.9",
    "profile": "balanced",
    "document": {
      "score": 37.2,
      "label": "H",
      "verdict": "human",
      "raw_label": "H",
      "policy": { "band": "800-inf", "threshold": 46.0 },
      "confidence": 0.82,
      "char_count": 2743,
      "axis_a": 21.4,
      "axis_b": 44.8,
      "axis_b_learned": 44.8,
      "axis_ppl": 0.31,
      "tri": { "fused": 0.371, "p_ppl": 0.31, "stack": 0.44, "regularity": 0.39 }
    },
    "signals": { "s1_classifier": 0.214, "s2_structure": 0.448, "s3_windows": 12 },
    "contributions": { "template_density": 0.31, "burstiness": -0.22 },
    "segments": [
      { "seq": 1, "name": "引言", "label": "H", "rate": 39.7,
        "text": "……", "evidence": ["uniform_style"] }
    ],
    "sentences": [
      { "seq": 1, "text": "……", "chars": 42, "p": 12.3, "ppl": 18.6, "band": "低" }
    ],
    "distribution": {
      "buckets": [ { "range": "0-10", "count": 18 } ],
      "total": 42, "mean": 18.4, "peak_range": "0-10",
      "high": 2, "mid": 5, "low": 35, "high_ratio": 4.8
    },
    "text_stats": { "chars": 2743, "cjk": 2412, "sentences": 42, "paragraphs": 29 },
    "elapsed_ms": 1840,
    "analyzed_at": "2026-12-06 21:30:00"
  }
}
```

要点：

- `rate` 与 `document.score` 一致，0–100，一位小数。
- `report` 序列化后不得超过 2MB（平台侧会校验深度与大小）。
- 相同文本 30 分钟内命中缓存，`elapsed_ms=0`、`cached=true`。

错误：

| 状态码 | 场景 |
| --- | --- |
| 401 | Token 不匹配 |
| 422 | 正文为空 / 超长 / 字段类型错误 |
| 500 | 内核异常（响应体带错误类型，不含堆栈） |

### 1.3 POST /report/pdf

```json
{
  "task_code": "WJ261206A1B2C3",
  "title": "论文标题",
  "author": "作者",
  "report": { "……": "即上文 report 对象" },
  "text": "正文原文",
  "submitted_at": "2026-12-06 21:20",
  "password": "PDF 编辑密码，可为空"
}
```

返回 `application/pdf`。`password` 非空时 PDF 为 AES-256：打开不需要密码，编辑 / 复制受限需密码。

### 1.4 POST /query

同步引擎不支持异步查询，固定返回：

```json
{ "status": "failed", "error": "sync engine, query not supported" }
```

## 2. 平台 → 引擎契约

平台通过 `.env` 的 `DETECT_API_URL` / `DETECT_API_KEY` 调用引擎，规则见 `site/docs/detect-api.md`：

- 连接超时 5s、总超时 60s，不跟随重定向，只接受 HTTP 200。
- 响应 A：`{status:"done", rate, report}`；响应 B：`{status:"processing", external_id}`。
- 引擎地址只由运维写入 `.env`，不接受用户输入（防 SSRF）。
- 未配置引擎时任务保持 `pending`，管理员可人工录入。

## 3. 平台内部接口

`console.php` 的写操作均为表单 POST，带 CSRF Token；管理后台路径以 `?p=admin*` 开头并在服务端校验 `role=admin`。对外不提供开放 API，避免被批量刷检测。

报告页 `?p=report&id=xx` 只允许任务所有者与管理员访问；`?p=pdf&id=xx` 校验登录态与属主后代理引擎生成 PDF。
