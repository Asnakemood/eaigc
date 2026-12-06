from __future__ import annotations

import math
import re
import os
import statistics
import threading
from dataclasses import dataclass, field
from pathlib import Path
from typing import Dict, List, Optional, Sequence, Tuple

from .learned import LearnedScorer
from .features import (
    CJK,
    STRICT_SPEC,
    SPEC,
    ReferenceStats,
    clean,
    document_features,
    linear_score,
    load_or_build_reference,
    split_sentences,
    split_clauses,
)

PROFILES = {
    "balanced": {"a": 0.55, "b": 0.45, "temp": 1.00, "spec": SPEC, "b_source": "learned"},
    "structure": {"a": 0.15, "b": 0.85, "temp": 1.25, "spec": STRICT_SPEC, "b_source": "heuristic"},
    "likelihood": {"a": 0.92, "b": 0.08, "temp": 1.00, "spec": SPEC, "b_source": "learned"},
}

CHAPTER_CUES: List[Tuple[str, str]] = [
    ("引言", "历史小论文，是高考历史主观题"),
    ("审题分型", "历史小论文题分两种"),
    ("审题三问", "拿到题目，先别急着写"),
    ("立意层次", "很多同学写小论文，最大的问题"),
    ("标题公式", "一个好的小论文标题"),
    ("分层结构", "观点立住了"),
    ("段落四步法", "很多同学写小论文，要么只有史实"),
    ("语言风格", "小论文是历史学科的答题"),
    ("结尾升华", "很多同学写结尾"),
    ("十种扣分点", "1．把主题当论点|1.把主题当论点"),
    ("真题示范", "以2025年山东高考第20题"),
    ("训练建议", "从现在到高考，建议你做三件事"),
]

LABELS = [(80.0, "A", "高度疑似 AI"), (60.0, "P/M", "疑似 AI"), (44.0, "U", "不确定 / 需人工复核"), (0.0, "H", "人工写作")]


def label_for(score: float) -> Tuple[str, str]:
    for th, code, text in LABELS:
        if score >= th:
            return code, text
    return "H", "人工写作"


@dataclass
class Chapter:
    name: str
    start: int
    end: int
    text: str
    p_ai: float = 0.0
    b_score: float = 0.0
    fused: float = 0.0
    label: str = "H"
    evidence: List[str] = field(default_factory=list)
    codes: Dict[str, int] = field(default_factory=dict)


class SlidingClassifier:
    def __init__(self, models_dir: Path, enabled: bool = True, window: int = 480, stride: int = 240) -> None:
        self.models_dir = Path(models_dir)
        self.enabled = enabled
        self.window = window
        self.stride = stride
        self._lock = threading.Lock()
        self._tok = None
        self._model = None
        self.load_error: Optional[str] = None
        if enabled:
            self._load()

    def _load(self) -> None:
        try:
            import torch
            from transformers import AutoTokenizer, AutoModelForSequenceClassification

            torch.set_num_threads(max(1, min(4, __import__("os").cpu_count() or 1)))
            path = self.models_dir / "zhv2"
            self._tok = AutoTokenizer.from_pretrained(str(path), local_files_only=True)
            self._model = AutoModelForSequenceClassification.from_pretrained(str(path), local_files_only=True).eval()
            self._torch = torch
        except Exception as exc:
            self.load_error = f"{type(exc).__name__}: {exc}"
            self.enabled = False

    @property
    def available(self) -> bool:
        return self.enabled and self._model is not None

    def windows(self, text: str) -> List[Tuple[int, int, str]]:
        out: List[Tuple[int, int, str]] = []
        n = len(text)
        if n <= self.window:
            return [(0, n, text)] if text.strip() else []
        pos = 0
        while pos < n:
            end = min(n, pos + self.window)
            seg = text[pos:end]
            if len(CJK.findall(seg)) >= 30:
                out.append((pos, end, seg))
            if end >= n:
                break
            pos += self.stride
        return out

    def score(self, text: str) -> Tuple[Optional[float], List[Tuple[int, int, float]]]:
        if not self.available or not text.strip():
            return None, []
        spans = self.windows(text)
        if not spans:
            return None, []
        probs: List[Tuple[int, int, float]] = []
        with self._lock, self._torch.inference_mode():
            for a, b, chunk in spans:
                enc = self._tok(chunk, truncation=True, max_length=512, return_tensors="pt")
                p = float(self._torch.softmax(self._model(**enc).logits, -1)[0, 1])
                probs.append((a, b, min(0.999, max(0.001, p))))
        if not probs:
            return None, []
        logits = [math.log(p / (1 - p)) for _, _, p in probs]
        weights = [1.0] * len(logits)
        if len(logits) > 2:
            weights[0] = weights[-1] = 0.6
        mean_logit = sum(l * w for l, w in zip(logits, weights)) / sum(weights)
        peak_logit = max(logits)
        mixed = 0.65 * mean_logit + 0.35 * peak_logit
        return 1.0 / (1.0 + math.exp(-mixed)), probs

    def score_native(self, text: str) -> Optional[float]:
        if not self.available or not text.strip():
            return None
        spans = self.windows(text)
        if not spans:
            return None
        with self._lock, self._torch.inference_mode():
            vals = []
            for _, _, chunk in spans:
                enc = self._tok(chunk, truncation=True, max_length=512, return_tensors="pt")
                vals.append(float(self._torch.softmax(self._model(**enc).logits, -1)[0, 1]))
        return statistics.fmean([min(0.999, max(0.001, v)) for v in vals]) if vals else None


class CoreV2:
    def __init__(self, engine_dir: Optional[Path] = None, enabled_models: bool = True) -> None:
        self.engine_dir = Path(engine_dir or Path(__file__).resolve().parent.parent)
        # 模型目录：优先 EAIGC_MODELS_DIR，缺省为 engine_dir/models
        models_env = os.environ.get("EAIGC_MODELS_DIR", "").strip()
        models_dir = Path(models_env) if models_env else (self.engine_dir / "models")
        self.clf = SlidingClassifier(models_dir, enabled_models)
        cache = self.engine_dir / "core_v2" / "reference_stats.json"
        # 参考语料目录（可选）：用于在缓存缺失时重建文风基线。
        # 用 EAIGC_REF_CORPUS 以 os.pathsep 分隔多个目录；默认取 engine_dir/corpus。
        corpus_env = os.environ.get("EAIGC_REF_CORPUS", "").strip()
        if corpus_env:
            corpus = [Path(x) for x in corpus_env.split(os.pathsep) if x.strip()]
        else:
            corpus = [self.engine_dir / "corpus"]
        self.stats: ReferenceStats = load_or_build_reference(cache, [p for p in corpus if p.exists()])
        mv25 = self.engine_dir / "core_v2" / "model_v25.json"
        mv24 = self.engine_dir / "core_v2" / "model_v24.json"
        mv23 = self.engine_dir / "core_v2" / "model_v23.json"
        mv22 = self.engine_dir / "core_v2" / "model_v22.json"
        pick = mv25 if mv25.exists() else (mv24 if mv24.exists() else (mv23 if mv23.exists() else (mv22 if mv22.exists() else self.engine_dir / "core_v2" / "model_v21.json")))
        self.learner = LearnedScorer(pick)
        self.learner_prev = LearnedScorer(self.engine_dir / "core_v2" / "model_v21.json")

    # 通用标题线索：Markdown 标题、第X章/节、一、二、、1. 等行首编号
    _GENERIC_HEAD = re.compile(
        r"^[ \t\u3000]*(?:#{1,4}[ \t]*\S.{0,38}"
        r"|第[一二三四五六七八九十百]+[章节篇部分][ \t]*\S.{0,38}"
        r"|[一二三四五六七八九十]+[、．.][ \t]*\S.{0,38}"
        r"|\d{1,2}[、．.][ \t]*\S.{0,38}"
        r"|[（(][一二三四五六七八九十]+[)）][ \t]*\S.{0,38})$",
        re.MULTILINE,
    )

    def _generic_marks(self, text: str) -> List[Tuple[int, str]]:
        """无内置线索时，按通用标题切章；命中过多或过少则退化为整篇。"""
        if os.environ.get("EAIGC_CHAPTER_FALLBACK", "1") != "1":
            return []
        marks: List[Tuple[int, str]] = []
        for m in self._GENERIC_HEAD.finditer(text):
            line = m.group(0).strip().lstrip("#").strip()
            if not line or line.endswith(("。", "，", "；", "：", "？", "！")):
                continue
            marks.append((m.start(), line[:24]))
        if not (2 <= len(marks) <= 15):
            return []
        if len(text) / len(marks) < 120:
            return []
        return marks

    def chapters(self, text: str) -> List[Chapter]:
        marks: List[Tuple[int, str]] = []
        for name, cue in CHAPTER_CUES:
            m = re.search(cue, text)
            if m:
                marks.append((m.start(), name))
        marks.sort()
        if not marks:
            marks = self._generic_marks(text)
        if not marks:
            return [Chapter("全文", 0, len(text), text)]
        marks = [marks[0]] + [m for i, m in enumerate(marks[1:], 1) if m[0] - marks[i - 1][0] > 120]
        if not marks:
            return [Chapter("全文", 0, len(text), text)]
        out: List[Chapter] = []
        for i, (pos, name) in enumerate(marks):
            end = marks[i + 1][0] if i + 1 < len(marks) else len(text)
            out.append(Chapter(name, pos, end, text[pos:end]))
        if marks[0][0] > 0:
            out.insert(0, Chapter("开篇", 0, marks[0][0], text[: marks[0][0]]))
        return out

    def analyze(self, text: str, profile: str = "balanced") -> Dict[str, object]:
        cfg = PROFILES.get(profile, PROFILES["balanced"])
        text = text.replace("\r\n", "\n")
        doc = document_features(text)
        codes = doc.pop("_template_codes", {})
        raw, contrib = linear_score(doc, self.stats, cfg["spec"], scale=0.34)
        b_heur = 1.0 / (1.0 + math.exp(-raw * cfg["temp"]))
        b_learn = self.learner.score(text) if self.learner.available else None
        b_raw = (b_learn if cfg["b_source"] == "learned" and b_learn is not None else b_heur)
        p_doc, windows = self.clf.score(text)
        a = p_doc if p_doc is not None else None
        fused = cfg["a"] * (a if a is not None else b_raw) + cfg["b"] * b_raw
        score = max(0.6, min(99.2, fused * 100))
        label, label_text = label_for(score)
        tri = None
        try:
            from .tri_axis import TriAxis
            ta = getattr(self, "_tri", None)
            if ta is None:
                ta = TriAxis()
                self._tri = ta
            if ta.available and os.environ.get("EAIGC_V27", "1") == "1":
                tri = ta.score(text, stack_prob=b_learn if b_learn is not None else b_raw)
                if tri:
                    try:
                        from .sentence_scan import SentenceScanner
                        tri["sentences"] = SentenceScanner(ta).scan(text)
                    except Exception:
                        tri["sentences"] = []
                    fused = tri["fused"]
                    score = tri["score"]
                    label, label_text = label_for(score)
                    try:
                        from .policy import Policy
                        pol = getattr(self, "_policy", None) or Policy()
                        self._policy = pol
                        label, label_text, th = pol.decide(score, len(text))
                        tri["policy"] = {"band": pol.explain(len(text))["band"], "threshold": th}
                    except Exception:
                        pass
        except Exception:
            tri = None

        chapters = self.chapters(text)
        for ch in chapters:
            chf = document_features(ch.text)
            ch_codes = chf.pop("_template_codes", {})
            ch_raw, ch_contrib = linear_score(chf, self.stats, cfg["spec"], scale=0.34)
            ch_heur = 1.0 / (1.0 + math.exp(-ch_raw * cfg["temp"]))
            ch_learn = self.learner.score(ch.text) if self.learner.available else None
            ch_b = ch_learn if cfg["b_source"] == "learned" and ch_learn is not None else ch_heur
            ch_a = self.clf.score_native(ch.text) if len(CJK.findall(ch.text)) >= 60 else None
            ch.fused = cfg["a"] * (ch_a if ch_a is not None else ch_b) + cfg["b"] * ch_b
            ch.p_ai = ch_a if ch_a is not None else ch_b
            ch.b_score = ch_b
            ch.label = label_for(ch.fused * 100)[0]
            ch.codes = ch_codes
            ev: List[str] = []
            hits = sum(ch_codes.values())
            if hits >= 4:
                ev.append("template_phrase")
            if ch_contrib.get("enumerator_density", 0) >= 0.6:
                ev.append("enumeration_pattern")
            if ch_contrib.get("skeleton_repeat", 0) >= 0.5:
                ev.append("skeleton_repeat")
            if ch_contrib.get("self_overlap", 0) >= 0.4:
                ev.append("self_similarity")
            if ch_contrib.get("you_density", 0) <= -0.5 or ch_contrib.get("colloquial_density", 0) <= -0.3:
                ev.append("human_markers")
            if ch_contrib.get("digit_density", 0) <= -0.4 or ch_contrib.get("date_density", 0) <= -0.4:
                ev.append("factual_density")
            ch.evidence = ev[:4] or ["uniform_style"]

        segs = []
        for i, ch in enumerate(chapters, 1):
            segs.append({
                "seq": i,
                "paragraph_index": i,
                "name": ch.name,
                "label": ch.label,
                "ai_probability": round(ch.p_ai, 4),
                "structure_score": round(ch.b_score, 4),
                "b_learned": round(ch_learn, 4) if ch_learn is not None else None,
                "fused": round(ch.fused, 4),
                "score": round(max(0.6, min(99.2, ch.fused * 100)), 1),
                "evidence": ch.evidence,
                "chars": len(CJK.findall(ch.text)),
                "excerpt": ch.text[:60],
            })

        sent_spans = split_sentences(text)
        sent_scores = []
        if windows:
            for a0, b0, p in windows:
                sent_scores.append({"start": a0, "end": b0, "p": round(p, 4)})

        agree = 0.5
        if a is not None:
            agree = 1.0 - abs(a - b_raw) / max(1e-6, 0.85)
        confidence = max(0.42, min(0.96, 0.55 + 0.35 * agree + 0.10 * min(1.0, len(CJK.findall(text)) / 3000)))

        evidence: List[str] = []
        if sum(codes.values()) >= 8:
            evidence.append("template_density_high")
        if contrib.get("self_overlap", 0) >= 0.4:
            evidence.append("self_similarity")
        if contrib.get("enumeration_density", 0) >= 0.6:
            evidence.append("enumeration_pattern")
        if contrib.get("you_density", 0) <= -0.5:
            evidence.append("human_markers")
        if contrib.get("digit_density", 0) <= -0.4:
            evidence.append("factual_density")
        if a is not None and a >= 0.5:
            evidence.append("ppl_low")

        return {
            "document": {
                "score": round(score, 1),
                "label": label,
                "verdict": "ai" if score >= 60 else ("uncertain" if score >= 44 else "human"),
                "confidence": round(confidence, 2),
                "ai_char_ratio": round(min(1.0, b_raw * 0.6 + (a or 0.0) * 0.4), 4) if label != "H" else 0.0,
                "char_count": len(CJK.findall(text)),
                "profile": profile,
                "axis_a": round(a * 100, 2) if a is not None else None,
                "axis_b": round(b_raw * 100, 2),
                "axis_b_heuristic": round(b_heur * 100, 2),
                "axis_b_learned": round(b_learn * 100, 2) if b_learn is not None else None,
                "axis_b_raw_logit": round(raw, 3),
                "tri": tri,
            },
            "signals": {
                "s1_classifier": round(a, 4) if a is not None else None,
                "s2_structure": round(b_raw, 4),
                "s3_windows": len(windows),
                "s4_stylometry": round(max(0.0, min(1.0, (contrib.get("mattr", 0) * -1 + contrib.get("template_density", 0)) / 2 + 0.35)), 4),
                "s5_polish": round(max(0.0, min(1.0, sum(codes.values()) / max(1, len(CJK.findall(text)) / 60))), 4),
                "s6_metadata": 0.0,
            },
            "contributions": contrib,
            "top_contributions": self.learner.top_contributions(text, 10) if self.learner.available else [],
            "template_codes": codes,
            "segments": segs,
            "windows": sent_scores,
            "model_version": "eaigc-core-v2.0",
            "profile": profile,
        }
