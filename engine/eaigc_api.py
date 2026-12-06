"""
E-AIGC 检测引擎服务（生产用）

在 core_v2（E-AIGC Core v1.4 定版内核）之上提供三件事：
1. POST /            —— 与 console.php 的 DetectApi 契约对接，同步返回检测结果；
2. POST /report/pdf  —— 生成商业级 PDF 检测报告，并用 owner 密码加密（免密可看、改需密码）；
3. GET  /health      —— 健康检查（模型、内核、PPL 轴加载状态）。

环境变量：
  EAIGC_ENGINE_TOKEN  必填，请求头 X-Engine-Token / Authorization: Bearer 二选一
  EAIGC_PROFILE       balanced|structure|likelihood，默认 balanced
  EAIGC_LM_DIR        Qwen2.5-0.5B 目录（PPL 轴），默认 ./data/lm05
  EAIGC_MODELS_DIR    两个分类器目录，默认 ./models
"""
from __future__ import annotations

import hashlib
import io
import json
import os
import time
from pathlib import Path
from typing import Any, Dict, List, Optional

from fastapi import FastAPI, HTTPException, Request
from fastapi.responses import JSONResponse, Response
from pydantic import BaseModel, Field

BASE = Path(__file__).resolve().parent
os.environ.setdefault("EAIGC_LM_DIR", str(BASE / "data" / "lm05"))
os.environ.setdefault("EAIGC_MODELS_DIR", str(BASE / "models"))

from core_v2.engine import CoreV2  # noqa: E402
from report_builder import build_report_html, encrypt_pdf  # noqa: E402

ENGINE_TOKEN = os.environ.get("EAIGC_ENGINE_TOKEN", "").strip()
PROFILE = os.environ.get("EAIGC_PROFILE", "balanced").strip() or "balanced"
ENGINE_VERSION = "eaigc-core-1.4"

app = FastAPI(title="E-AIGC Engine", version=ENGINE_VERSION, docs_url=None, redoc_url=None, openapi_url=None)
_state: Dict[str, Any] = {"engine": None, "loaded_at": None, "error": None}


class TaskIn(BaseModel):
    task_code: str = Field(default="", max_length=40)
    title: str = Field(default="", max_length=200)
    author: str = Field(default="", max_length=80)
    text: str = Field(min_length=1, max_length=60000)
    consent: bool = False


class ReportIn(BaseModel):
    task_code: str = Field(default="", max_length=40)
    title: str = Field(default="", max_length=200)
    author: str = Field(default="", max_length=80)
    report: Dict[str, Any]
    text: str = Field(default="", max_length=60000)
    submitted_at: str = Field(default="", max_length=32)
    password: str = Field(default="", max_length=64)


def _engine() -> CoreV2:
    if _state["engine"] is None:
        try:
            _state["engine"] = CoreV2(engine_dir=BASE, enabled_models=True)
            _state["loaded_at"] = time.time()
        except Exception as exc:  # pragma: no cover
            _state["error"] = f"{type(exc).__name__}: {exc}"
            raise
    return _state["engine"]


def _auth(request: Request) -> None:
    if not ENGINE_TOKEN:
        return
    got = request.headers.get("X-Engine-Token", "")
    if not got:
        auth = request.headers.get("Authorization", "")
        if auth.lower().startswith("bearer "):
            got = auth[7:].strip()
    if got != ENGINE_TOKEN:
        raise HTTPException(status_code=401, detail="invalid engine token")


def _bucket(p: float) -> int:
    return min(9, max(0, int(p // 10)))


def _distribution(sentences: List[Dict[str, Any]]) -> Dict[str, Any]:
    buckets = [0] * 10
    for s in sentences:
        buckets[_bucket(float(s.get("p", 0.0)))] += 1
    total = len(sentences) or 1
    high = sum(1 for s in sentences if float(s.get("p", 0.0)) >= 60)
    mid = sum(1 for s in sentences if 40 <= float(s.get("p", 0.0)) < 60)
    low = total - high - mid if sentences else 0
    mean = round(sum(float(s.get("p", 0.0)) for s in sentences) / total, 1) if sentences else 0.0
    peak = max(range(10), key=lambda i: buckets[i]) if sentences else 0
    return {
        "buckets": [{"range": f"{i * 10}-{i * 10 + 10}", "count": buckets[i]} for i in range(10)],
        "total": len(sentences),
        "mean": mean,
        "peak_range": f"{peak * 10}-{peak * 10 + 10}",
        "high": high,
        "mid": mid,
        "low": low,
        "high_ratio": round(high / total * 100, 1) if sentences else 0.0,
    }


def _sentences(text: str, tri: Dict[str, Any], windows: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
    """优先用句级模型（SentenceScanner），退化时用滑动窗口概率覆盖全文句子。"""
    out: List[Dict[str, Any]] = []
    raw = (tri or {}).get("sentences") or []
    if raw:
        for i, s in enumerate(raw, 1):
            p = float(s.get("suspicion_100", s.get("suspicion", 0) * 100) or 0)
            out.append({
                "seq": i,
                "text": str(s.get("text", ""))[:600],
                "chars": int(s.get("chars", len(str(s.get("text", ""))))) ,
                "p": round(p, 1),
                "ppl": s.get("ppl"),
                "band": s.get("band") or ("高" if p >= 62 else ("中" if p >= 42 else "低")),
            })
        return out
    if windows:
        for i, w in enumerate(windows, 1):
            a, b = int(w.get("start", 0)), int(w.get("end", 0))
            frag = text[a:b][:600]
            if not frag.strip():
                continue
            p = float(w.get("p", 0.0)) * 100
            out.append({"seq": i, "text": frag, "chars": b - a, "p": round(p, 1),
                        "band": "高" if p >= 62 else ("中" if p >= 42 else "低")})
    return out


@app.on_event("startup")
def _warmup() -> None:
    try:
        _engine()
    except Exception:
        pass


@app.get("/health")
def health() -> Dict[str, Any]:
    eng = _state["engine"]
    return {
        "status": "ok" if eng is not None else "degraded",
        "version": ENGINE_VERSION,
        "profile": PROFILE,
        "engine_loaded": eng is not None,
        "load_error": _state["error"],
        "lm_dir": os.environ.get("EAIGC_LM_DIR", ""),
        "models_dir": os.environ.get("EAIGC_MODELS_DIR", ""),
        "clf_available": bool(getattr(getattr(eng, "clf", None), "available", False)) if eng else False,
        "learner_available": bool(getattr(getattr(eng, "learner", None), "available", False)) if eng else False,
    }


@app.post("/")
def analyze(req: TaskIn, request: Request) -> JSONResponse:
    _auth(request)
    text = req.text.replace("\r\n", "\n").strip()
    if len(text) < 1:
        raise HTTPException(status_code=422, detail="empty text")
    t0 = time.time()
    ck = hashlib.sha256((PROFILE + "\x00" + text).encode("utf-8")).hexdigest()
    cache = _state.setdefault("cache", {})
    hit = cache.get(ck)
    if hit and time.time() - hit[0] < 1800:
        body = dict(hit[1])
        rep = dict(body["report"])
        rep["elapsed_ms"] = 0
        rep["cached"] = True
        body["report"] = rep
        return JSONResponse(body)
    eng = _engine()
    res = eng.analyze(text, profile=PROFILE)
    doc = dict(res.get("document") or {})
    tri_raw = doc.get("tri") or {}
    if not isinstance(tri_raw, dict):
        tri_raw = {}
    sents = _sentences(text.rstrip(), tri_raw, list(res.get("windows") or []))
    tri = {k: v for k, v in tri_raw.items() if k != "sentences"}
    # 判定与阈值统一走 Policy（长度分档），避免内核 label 与 verdict 口径不一致
    try:
        from core_v2.policy import Policy
        _pol = _state.get("policy") or Policy()
        _state["policy"] = _pol
        label, verdict, threshold = _pol.decide(float(doc.get("score") or 0.0), len(text))
        policy_info = {"threshold": threshold, "band": _pol.explain(len(text)).get("band", "")}
    except Exception:
        label = "A" if float(doc.get("score") or 0) >= 88 else ("P/M" if float(doc.get("score") or 0) >= 70 else ("U" if float(doc.get("score") or 0) >= 46 else "H"))
        verdict = "ai" if float(doc.get("score") or 0) >= 70 else ("uncertain" if float(doc.get("score") or 0) >= 46 else "human")
        threshold = 0.0
        policy_info = {"threshold": 0.0, "band": ""}

    segs: List[Dict[str, Any]] = []
    for s in (res.get("segments") or []):
        rate = None
        try:
            rate = round(float(s.get("rate", s.get("fused", 0) * 100)), 1)
        except Exception:
            rate = None
        segs.append({
            "seq": s.get("seq"),
            "name": s.get("name", ""),
            "label": s.get("label", ""),
            "rate": rate,
            "text": str(s.get("text") or s.get("excerpt") or "")[:3000],
            "evidence": s.get("evidence") or [],
        })
    dist = _distribution(sents)
    report: Dict[str, Any] = {
        "engine": ENGINE_VERSION,
        "model_version": res.get("model_version"),
        "profile": PROFILE,
        "document": {
            "score": doc.get("score"),
            "label": label,
            "verdict": verdict,
            "policy": policy_info,
            "raw_label": doc.get("label"),
            "confidence": doc.get("confidence"),
            "char_count": doc.get("char_count"),
            "axis_a": doc.get("axis_a"),
            "axis_b": doc.get("axis_b"),
            "axis_b_learned": doc.get("axis_b_learned"),
            "axis_ppl": (tri or {}).get("p_ppl") if isinstance(tri, dict) else None,
            "tri": tri if isinstance(tri, dict) else None,
        },
        "signals": res.get("signals") or {},
        "contributions": res.get("contributions") or {},
        "segments": segs,
        "sentences": sents,
        "distribution": dist,
        "text_stats": {
            "chars": len(text),
            "cjk": doc.get("char_count"),
            "sentences": len(sents),
            "paragraphs": text.count("\n") + 1,
        },
        "elapsed_ms": int((time.time() - t0) * 1000),
        "analyzed_at": time.strftime("%Y-%m-%d %H:%M:%S"),
    }
    body = {
        "status": "done",
        "rate": float(doc.get("score") or 0.0),
        "report": report,
    }
    cache[ck] = (time.time(), body)
    if len(cache) > 12:
        for k in sorted(cache, key=lambda x: cache[x][0])[:4]:
            cache.pop(k, None)
    return JSONResponse(body)


@app.post("/query")
def query() -> JSONResponse:
    return JSONResponse({"status": "failed", "error": "sync engine, query not supported"})


@app.post("/report/pdf")
def report_pdf(req: ReportIn, request: Request) -> Response:
    _auth(request)
    pk = hashlib.sha256((req.password + "\x00" + json.dumps(req.report, sort_keys=True, ensure_ascii=False)).encode("utf-8")).hexdigest()
    pcache = _state.setdefault("pdf_cache", {})
    cached = pcache.get(pk)
    if cached and time.time() - cached[0] < 3600:
        data = cached[1]
        name = (req.task_code or "report").replace("/", "_")
        return Response(content=data, media_type="application/pdf", headers={
            "Content-Disposition": f'attachment; filename="E-AIGC-{name}.pdf"',
            "Content-Length": str(len(data)),
            "X-Report-Cache": "hit",
        })
    try:
        from report_v2 import build_pdf  # coreV2 三页版式：Jinja2 → Chromium → AES-256
        data = build_pdf(req.report, req.text, req.title, req.author, req.task_code,
                         req.submitted_at, req.password, BASE)
    except HTTPException:
        raise
    except Exception as exc:  # pragma: no cover
        raise HTTPException(status_code=500, detail=f"pdf build failed: {type(exc).__name__}: {exc}") from exc
    name = (req.task_code or "report").replace("/", "_")
    pcache[pk] = (time.time(), data)
    if len(pcache) > 6:
        for k in sorted(pcache, key=lambda x: pcache[x][0])[:2]:
            pcache.pop(k, None)
    return Response(content=data, media_type="application/pdf", headers={
        "Content-Disposition": f'attachment; filename="E-AIGC-{name}.pdf"',
        "Content-Length": str(len(data)),
    })


@app.exception_handler(HTTPException)
async def _http_error(request: Request, exc: HTTPException) -> JSONResponse:
    return JSONResponse(status_code=exc.status_code, content={"error": {"code": exc.status_code, "message": exc.detail}})
