"""
Model adapter for E-AIGC.

Two compact, CPU-friendly open-source detectors are used:
- Chinese: yuchuantian/AIGC_detector_zhv2 (Apache-2.0, Chinese-RoBERTa-wwm-ext)
- English: yuchuantian/AIGC_detector_env2 (Apache-2.0, RoBERTa-base)

Both are binary classifiers whose index 1 is the AI-generated class.  The
adapter is deliberately optional: if weights or torch are unavailable, the
statistical engine still returns a result instead of failing the request.
"""
from __future__ import annotations

import os
import threading
from pathlib import Path
from typing import List, Optional

import torch

torch.set_num_threads(max(1, min(4, os.cpu_count() or 1)))


class ModelAdapter:
    def __init__(self, models_dir: Path | None = None, enabled: bool = True) -> None:
        self.models_dir = models_dir or Path(__file__).resolve().parent / "models"
        self.enabled = enabled and os.environ.get("EAIGC_MODELS", "1") != "0"
        self._lock = threading.Lock()
        self._models: dict[str, tuple] = {}
        self.load_errors: dict[str, str] = {}
        if self.enabled:
            self._load("zh")
            self._load("en")

    def _paths(self, lang: str) -> Path:
        return self.models_dir / ("zhv2" if lang == "zh" else "env2")

    def _load(self, lang: str) -> None:
        path = self._paths(lang)
        if not path.exists():
            self.load_errors[lang] = f"model directory not found: {path}"
            return
        try:
            from transformers import AutoTokenizer, AutoModelForSequenceClassification

            tokenizer = AutoTokenizer.from_pretrained(str(path), local_files_only=True)
            model = AutoModelForSequenceClassification.from_pretrained(
                str(path), local_files_only=True
            ).eval()
            self._models[lang] = (tokenizer, model)
        except Exception as exc:  # pragma: no cover - environment dependent
            self.load_errors[lang] = f"{type(exc).__name__}: {exc}"

    def available(self, lang: str) -> bool:
        return lang in self._models

    def score(self, text: str, lang: str) -> Optional[float]:
        """Return P(AI) for a document, or None when the model is unavailable."""
        if not text.strip():
            return None
        scores = self.score_batch([text], lang)
        return scores[0] if scores else None

    def score_batch(self, texts: List[str], lang: str, max_length: int = 512) -> List[Optional[float]]:
        if not self.enabled or lang not in self._models or not texts:
            return [None] * len(texts)
        tokenizer, model = self._models[lang]
        try:
            with self._lock, torch.inference_mode():
                batch = tokenizer(
                    texts,
                    padding=True,
                    truncation=True,
                    max_length=max_length,
                    return_tensors="pt",
                )
                logits = model(**batch).logits
                probs = torch.softmax(logits, dim=-1)[:, 1].cpu().tolist()
                return [float(x) for x in probs]
        except Exception:
            return [None] * len(texts)
