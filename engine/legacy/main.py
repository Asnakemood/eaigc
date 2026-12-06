from __future__ import annotations

import base64
import binascii
import io
import os
import re
from contextlib import asynccontextmanager
from pathlib import Path
from typing import Any, Dict, Optional

from fastapi import FastAPI, HTTPException, Request
from fastapi.responses import JSONResponse, Response
from pydantic import BaseModel, Field

from detector import DetectionEngine
try:
    from core_v2.engine import CoreV2
except Exception:
    CoreV2 = None
from reporting import build_docx, build_pdf

ENGINE_VERSION = "eaigc-mvp-2026.11"
ENGINE_TOKEN = os.environ.get("EAIGC_ENGINE_TOKEN", "").strip()


class AnalyzeRequest(BaseModel):
    text: str = Field(min_length=1, max_length=20000)
    mode: str = Field(default="fast", pattern="^(fast|deep)$")
    lang: str = "auto"
    metadata: Optional[Dict[str, Any]] = None


class ExtractRequest(BaseModel):
    filename: str
    content_base64: str


class ReportRequest(BaseModel):
    result: Dict[str, Any]
    title: str = "E-AIGC 检测报告"


@asynccontextmanager
async def lifespan(app: FastAPI):
    models_enabled = os.environ.get("EAIGC_MODELS", "1") != "0"
    models_dir = os.environ.get("EAIGC_MODELS_DIR") or str(Path(__file__).resolve().parent / "models")
    app.state.engine = DetectionEngine(models_dir=models_dir, models_enabled=models_enabled)
    yield


app = FastAPI(title="E-AIGC Engine", version=ENGINE_VERSION, lifespan=lifespan)


def _check_token(request: Request) -> None:
    if ENGINE_TOKEN and request.headers.get("X-Engine-Token", "") != ENGINE_TOKEN:
        raise HTTPException(status_code=401, detail="invalid engine token")


def _corev2():
    eng = getattr(app.state, "corev2", None)
    if eng is None:
        eng = CoreV2() if CoreV2 is not None else None
        app.state.corev2 = eng
    return eng


@app.post("/v1/analyze2")
def analyze2(req: AnalyzeRequest, request: Request):
    _check_token(request)
    eng = _corev2()
    if eng is None:
        raise HTTPException(status_code=503, detail="core v2 not available")
    res = eng.analyze(req.text, profile="balanced")
    return {"request_id": "req_corev2", "status": "succeeded", "engine": "core-v1.4",
            "document": {"score": res.get("document", {}).get("score", res.get("score")), "label": res.get("document", {}).get("label", res.get("label")), "verdict": res.get("document", {}).get("verdict", res.get("verdict")), "char_count": res.get("document", {}).get("char_count", 0), "tri": res.get("document", {}).get("tri"), "confidence": 0.0, "confidence_interval": [0, 0]},
            "axes": {"a": res.get("document", {}).get("axis_a"), "b": res.get("document", {}).get("axis_b_learned")},
            "model_version": res.get("model_version"), "chapters": res.get("chapters")}


@app.get("/health")
def health(request: Request):
    engine: DetectionEngine = request.app.state.engine
    return {
        "status": "ok",
        "version": ENGINE_VERSION,
        "models": {
            "zh": engine.models.available("zh"),
            "en": engine.models.available("en"),
            "errors": engine.models.load_errors,
        },
    }


@app.post("/v1/analyze")
def analyze(payload: AnalyzeRequest, request: Request):
    _check_token(request)
    engine: DetectionEngine = request.app.state.engine
    try:
        return engine.analyze(payload.text, payload.mode, payload.lang, payload.metadata)
    except Exception as exc:
        raise HTTPException(status_code=500, detail=f"analyze failed: {exc}") from exc


@app.post("/v1/extract")
def extract(payload: ExtractRequest, request: Request):
    _check_token(request)
    try:
        raw = base64.b64decode(payload.content_base64, validate=True)
    except (binascii.Error, ValueError) as exc:
        raise HTTPException(status_code=400, detail="invalid base64 payload") from exc
    if len(raw) > 20 * 1024 * 1024:
        raise HTTPException(status_code=413, detail="file too large")
    name = payload.filename.lower()
    try:
        if name.endswith(".docx"):
            from docx import Document

            doc = Document(io.BytesIO(raw))
            text = "\n".join(p.text for p in doc.paragraphs)
        elif name.endswith(".pdf"):
            from pypdf import PdfReader

            reader = PdfReader(io.BytesIO(raw))
            text = "\n".join((page.extract_text() or "") for page in reader.pages)
        elif name.endswith((".html", ".htm")):
            text = _strip_html(raw.decode("utf-8", errors="ignore"))
        else:
            try:
                text = raw.decode("utf-8")
            except UnicodeDecodeError:
                text = raw.decode("gb18030", errors="ignore")
    except Exception as exc:
        raise HTTPException(status_code=422, detail=f"extract failed: {exc}") from exc
    text = re.sub(r"\n{3,}", "\n\n", text).strip()
    if not text:
        raise HTTPException(status_code=422, detail="no text found in file")
    return {"filename": payload.filename, "text": text, "char_count": len(text)}


def _strip_html(value: str) -> str:
    value = re.sub(r"<(script|style)[^>]*>[\s\S]*?</\1>", " ", value, flags=re.I)
    value = re.sub(r"<br\s*/?>", "\n", value, flags=re.I)
    value = re.sub(r"</p\s*>", "\n", value, flags=re.I)
    value = re.sub(r"<[^>]+>", " ", value)
    value = re.sub(r"[ \t]+", " ", value)
    return value


@app.post("/v1/report/pdf")
def report_pdf(payload: ReportRequest, request: Request):
    _check_token(request)
    try:
        pdf = build_pdf(payload.result, payload.title)
    except Exception as exc:
        raise HTTPException(status_code=500, detail=f"pdf build failed: {exc}") from exc
    return Response(content=pdf, media_type="application/pdf", headers={
        "Content-Disposition": 'attachment; filename="E-AIGC-report.pdf"'
    })


@app.post("/v1/report/docx")
def report_docx(payload: ReportRequest, request: Request):
    _check_token(request)
    try:
        data = build_docx(payload.result, payload.title)
    except Exception as exc:
        raise HTTPException(status_code=500, detail=f"docx build failed: {exc}") from exc
    return Response(content=data, media_type="application/vnd.openxmlformats-officedocument.wordprocessingml.document", headers={
        "Content-Disposition": 'attachment; filename="E-AIGC-report.docx"'
    })


@app.exception_handler(HTTPException)
async def http_exception_handler(request: Request, exc: HTTPException):
    return JSONResponse(status_code=exc.status_code, content={"error": {"code": exc.status_code, "message": exc.detail}})
