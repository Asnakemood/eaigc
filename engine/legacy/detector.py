"""
E-AIGC lightweight detection engine.

The engine implements the document's "six signals, layered fusion" idea in a
CPU-friendly way:

S1 supervised classifier  : optional Chinese/English transformer
S2 curvature proxy        : character n-gram repetition / entropy
S3 binoculars             : not executed in MVP (null, reserved)
S4 stylometry             : length, punctuation, burstiness, lexical diversity
S5 AI-polish              : template phrases, AI discourse markers, first-person
S6 metadata               : caller-supplied AIGC metadata flag

Per-segment probabilities are calibrated with a logistic link and smoothed
towards the document prior, so a single short sentence cannot dominate the
result.  The document score is an aggregate of mean, max and high-risk ratio,
not a plain average.
"""
from __future__ import annotations

import hashlib
import math
import re
import time
from dataclasses import dataclass, field
from datetime import datetime, timezone
from typing import Any, Dict, Iterable, List, Optional, Tuple

from model_adapter import ModelAdapter

CJK_RE = re.compile(r"[\u3400-\u9fff]")
LATIN_RE = re.compile(r"[A-Za-z]")
SENT_END_RE = re.compile(r"[。！？!?；;]")
PARA_RE = re.compile(r"[^\n]+")
CLAUSE_RE = re.compile(r"[^，,。！？!?；;：:]+")
CODE_RE = re.compile(r"```[\s\S]*?```|`[^`\n]+`")

ZH_TEMPLATES = [
    "首先", "其次", "再次", "最后", "综上所述", "总而言之", "由此可见",
    "值得注意的是", "不难发现", "显而易见", "总的来说", "换句话说",
    "随着", "在当今", "在这个", "一方面", "另一方面", "不仅", "而且",
    "因此", "从而", "此外", "与此同时", "在此基础上",
]
EN_TEMPLATES = [
    "moreover", "furthermore", "in conclusion", "in summary", "to sum up",
    "it is important to note", "it is worth noting", "in today's",
    "plays a crucial role", "plays a vital role", "a wide range of",
    "not only", "but also", "on the other hand", "firstly", "secondly",
    "finally", "ultimately", "overall", "therefore", "consequently",
    "in addition", "additionally", "as a result",
]
ZH_AI_PHRASES = [
    "随着人工智能技术的快速发展", "随着科技的不断进步", "在数字化时代",
    "具有重要的意义", "提供了新的思路", "发挥着重要作用", "起到了积极作用",
    "极大地提高了", "有效地促进了", "为...提供了", "不可忽视", "日益凸显",
    "面临着新的挑战", "迎来了新的机遇", "深度融合", "赋能",
]
EN_AI_PHRASES = [
    "in the rapidly evolving landscape", "in today's fast-paced",
    "has emerged as", "transformative force", "unprecedented opportunities",
    "streamline workflows", "enhance productivity", "ethical implications",
    "a balanced approach", "navigate this complex terrain",
    "it is essential to", "significant attention", "facilitate",
]
ZH_HUMAN_MARKERS = [
    "我", "你", "他", "她", "昨天", "今天", "前天", "觉得", "感觉",
    "其实", "有点", "挺", "吧", "呢", "啦", "啊", "嘛", "后来",
    "一会儿", "然后", "结果", "反正", "干脆", "随手", "顺便",
]
EN_HUMAN_MARKERS = [
    " i ", " i'm ", " my ", " me ", " yesterday", " today", " actually",
    " kind of ", " sort of ", " anyway", " though", " well ", " just ",
    " really ", " pretty ", " a bit ", " to be honest",
]
TRANSLATIONESE = [
    "对于...来说", "被认为是", "被称为", "进行了", "存在着", "具有...的特点",
    "在...方面", "以及", "并且", "之一", "使得", "从而使得", "由于...的原因",
    "of the", "it is ... that", "one of the", "in terms of", "with regard to",
]

PUNCT_RE = re.compile(r"[，,。！？!?；;：:、…—\-（）()《》\"'“”‘’]")
COMMA_RE = re.compile(r"[，,]")
EXCL_RE = re.compile(r"[！!]")
QUESTION_RE = re.compile(r"[？?]")
DIGIT_RE = re.compile(r"[0-9]")


def _clamp(value: float, low: float = 0.0, high: float = 1.0) -> float:
    return max(low, min(high, value))


def _sig(x: float) -> float:
    if x >= 36:
        return 1.0
    if x <= -36:
        return 0.0
    return 1.0 / (1.0 + math.exp(-x))


def _logit(p: float) -> float:
    p = _clamp(p, 1e-4, 1 - 1e-4)
    return math.log(p / (1 - p))


def language_of(text: str) -> str:
    cjk = len(CJK_RE.findall(text))
    latin = len(LATIN_RE.findall(text))
    if cjk + latin == 0:
        return "mixed"
    cjk_ratio = cjk / max(1, cjk + latin)
    if cjk >= 8 and latin >= 8 and 0.18 <= cjk_ratio <= 0.82:
        return "mixed"
    if cjk_ratio > 0.55:
        return "zh"
    if cjk_ratio < 0.25:
        return "en"
    return "mixed"


@dataclass
class Segment:
    seq: int
    paragraph_index: int
    start: int
    end: int
    text: str
    lang: str
    excluded: bool = False
    p: float = 0.0
    confidence: float = 0.5
    label: str = "U"
    evidence: List[str] = field(default_factory=list)
    features: Dict[str, float] = field(default_factory=dict)


def _trim_span(text: str, start: int, end: int) -> Tuple[int, int, str]:
    while start < end and text[start].isspace():
        start += 1
    while end > start and text[end - 1].isspace():
        end -= 1
    return start, end, text[start:end]


def split_segments(text: str) -> List[Segment]:
    """Split into paragraphs and sentences while retaining code-point offsets."""
    segments: List[Segment] = []
    seq = 1
    code_spans = [(m.start(), m.end()) for m in CODE_RE.finditer(text)]
    for pidx, pm in enumerate(PARA_RE.finditer(text), start=1):
        paragraph = pm.group(0)
        base = pm.start()
        for sm in re.finditer(r"[^。！？!?；;]+(?:[。！？!?；;]+|$)", paragraph):
            start, end, chunk = _trim_span(text, base + sm.start(), base + sm.end())
            if not chunk:
                continue
            excluded = any(cs <= start and end <= ce for cs, ce in code_spans)
            segments.append(
                Segment(
                    seq=seq,
                    paragraph_index=pidx,
                    start=start,
                    end=end,
                    text=chunk,
                    lang=language_of(chunk),
                    excluded=excluded,
                )
            )
            seq += 1
    return segments


def _count_phrases(text: str, phrases: Iterable[str]) -> int:
    lower = text.lower()
    total = 0
    for phrase in phrases:
        if "..." in phrase:
            parts = [p for p in phrase.split("...") if p]
            if len(parts) >= 2:
                # Cheap proximity match; enough for a countable style signal.
                a, b = parts[0], parts[1]
                if a in text and b in text:
                    total += 1
        elif phrase.lower() in lower:
            total += 1
    return total


def _density(count: int, char_count: int, unit: int = 100) -> float:
    return _clamp(count / max(1.0, char_count / unit), 0.0, 1.0)


def _bigram_curvature(text: str) -> float:
    clean = re.sub(r"\s+", "", text)
    if len(clean) < 8:
        return 0.0
    bigrams = [clean[i:i + 2] for i in range(len(clean) - 1)]
    unique = len(set(bigrams))
    repeat_ratio = 1.0 - unique / max(1, len(bigrams))
    return _clamp(repeat_ratio * 2.2, 0.0, 1.0)


def _clause_lengths(text: str) -> List[int]:
    parts = [p.strip() for p in CLAUSE_RE.findall(text)]
    return [len(p) for p in parts if p]


def document_features(text: str, segments: List[Segment]) -> Dict[str, float]:
    active = [s for s in segments if not s.excluded]
    lengths = [len(s.text) for s in active] or [len(text)]
    mean_len = sum(lengths) / len(lengths)
    std_len = (sum((x - mean_len) ** 2 for x in lengths) / len(lengths)) ** 0.5
    burstiness = std_len / max(1.0, mean_len)
    uniformity = _clamp(1.0 - burstiness * 1.8)

    char_count = max(1, sum(len(s.text) for s in active))
    template_count = sum(_count_phrases(s.text, ZH_TEMPLATES + EN_TEMPLATES) for s in active)
    ai_phrase_count = sum(_count_phrases(s.text, ZH_AI_PHRASES + EN_AI_PHRASES) for s in active)
    human_count = sum(_count_phrases(s.text, ZH_HUMAN_MARKERS + EN_HUMAN_MARKERS) for s in active)
    trans_count = sum(_count_phrases(s.text, TRANSLATIONESE) for s in active)

    punct = len(PUNCT_RE.findall(text))
    comma = len(COMMA_RE.findall(text))
    exclamation = len(EXCL_RE.findall(text))
    question = len(QUESTION_RE.findall(text))
    digits = len(DIGIT_RE.findall(text))
    lexical_diversity = len(set(re.sub(r"\s+", "", text))) / max(1, len(re.sub(r"\s+", "", text)))

    clauses = _clause_lengths(text)
    clause_mean = sum(clauses) / len(clauses) if clauses else 0
    clause_std = ((sum((x - clause_mean) ** 2 for x in clauses) / len(clauses)) ** 0.5) if clauses else 0
    clause_uniformity = _clamp(1.0 - (clause_std / max(1.0, clause_mean)) * 2.0)

    return {
        "char_count": float(char_count),
        "mean_sentence_len": mean_len,
        "std_sentence_len": std_len,
        "burstiness": burstiness,
        "uniformity": uniformity,
        "clause_uniformity": clause_uniformity,
        "template_density": _density(template_count, char_count),
        "ai_phrase_density": _density(ai_phrase_count, char_count),
        "human_marker_density": _density(human_count, char_count),
        "translationese": _density(trans_count, char_count),
        "punct_density": _clamp(punct / max(1, char_count)),
        "comma_ratio": _clamp(comma / max(1, punct)),
        "exclamation_ratio": _clamp(exclamation / max(1, punct)),
        "question_ratio": _clamp(question / max(1, punct)),
        "digit_ratio": _clamp(digits / max(1, char_count)),
        "lexical_diversity": _clamp(lexical_diversity),
        "curvature": _bigram_curvature(text),
    }


def segment_heuristic(text: str, doc: Dict[str, float], lang: str) -> Dict[str, float]:
    n = max(1, len(text))
    template = _density(_count_phrases(text, ZH_TEMPLATES + EN_TEMPLATES), n)
    ai_phrase = _density(_count_phrases(text, ZH_AI_PHRASES + EN_AI_PHRASES), n)
    human = _density(_count_phrases(text, ZH_HUMAN_MARKERS + EN_HUMAN_MARKERS), n)
    trans = _density(_count_phrases(text, TRANSLATIONESE), n)
    punct = len(PUNCT_RE.findall(text))
    comma = len(COMMA_RE.findall(text))
    exclamation = len(EXCL_RE.findall(text))
    question = len(QUESTION_RE.findall(text))
    digits = len(DIGIT_RE.findall(text))
    curvature = _bigram_curvature(text)
    lexical = len(set(re.sub(r"\s+", "", text))) / max(1, len(re.sub(r"\s+", "", text)))
    clause_uniformity = 1.0
    clauses = _clause_lengths(text)
    if clauses:
        cm = sum(clauses) / len(clauses)
        cs = (sum((x - cm) ** 2 for x in clauses) / len(clauses)) ** 0.5
        clause_uniformity = _clamp(1.0 - (cs / max(1.0, cm)) * 2.0)

    z = -2.35
    z += 2.65 * template
    z += 2.20 * ai_phrase
    z += 1.25 * doc["uniformity"]
    z += 0.55 * clause_uniformity
    z += 1.10 * curvature
    z += 0.70 * _clamp(comma / max(1, punct))
    z -= 1.55 * human
    z -= 0.95 * _clamp(exclamation / max(1, punct))
    z -= 0.65 * _clamp(question / max(1, punct))
    z -= 0.55 * _clamp(digits / n)
    z += 0.45 * (1.0 - lexical)
    if lang == "en":
        z -= 0.20

    return {
        "template_density": template,
        "ai_phrase_density": ai_phrase,
        "human_marker_density": human,
        "translationese": trans,
        "curvature": curvature,
        "comma_ratio": _clamp(comma / max(1, punct)),
        "exclamation_ratio": _clamp(exclamation / max(1, punct)),
        "question_ratio": _clamp(question / max(1, punct)),
        "digit_ratio": _clamp(digits / n),
        "lexical_diversity": _clamp(lexical),
        "clause_uniformity": clause_uniformity,
        "heuristic_logit": z,
    }


def _label_for(p: float, text: str, f: Dict[str, float]) -> str:
    n = len(text)
    if n < 18:
        if p >= 0.86:
            return "A"
        return "U" if p >= 0.42 else "H"
    if p >= 0.80:
        return "A"
    if p >= 0.62:
        if f["template_density"] >= 0.35 or f["ai_phrase_density"] >= 0.30:
            return "P"
        return "M"
    if p < 0.44:
        return "H"
    return "U"


LABEL_TEXT = {
    "H": "人工写作",
    "A": "疑似 AI 生成",
    "P": "疑似 AI 润色",
    "M": "混合",
    "U": "证据不足",
    "T": "机器翻译",
}
LABEL_VERDICT = {
    "H": "human",
    "U": "uncertain",
    "P": "likely_ai_polished",
    "M": "likely_ai_polished",
    "A": "likely_ai",
    "T": "uncertain",
}

VERSION = "eaigc-mvp-2026.11"


class DetectionEngine:
    def __init__(self, models_dir: Optional[str] = None, models_enabled: bool = True) -> None:
        from pathlib import Path

        self.models = ModelAdapter(Path(models_dir) if models_dir else None, enabled=models_enabled)

    def analyze(
        self,
        text: str,
        mode: str = "fast",
        lang_hint: str = "auto",
        metadata: Optional[Dict[str, Any]] = None,
    ) -> Dict[str, Any]:
        started = time.time()
        text = text.replace("\r\n", "\n").replace("\r", "\n")
        segments = split_segments(text)
        if not segments:
            segments = [
                Segment(1, 1, 0, len(text), text, language_of(text)) if text else
                Segment(1, 1, 0, 0, "", "mixed")
            ]
        doc = document_features(text, segments)
        primary = language_of(text) if lang_hint == "auto" else lang_hint
        model_lang = primary if primary in ("zh", "en") else ("zh" if len(CJK_RE.findall(text)) >= len(LATIN_RE.findall(text)) else "en")

        doc_model = self.models.score(text[:4000], model_lang) if self.models.available(model_lang) else None
        sentence_model: List[Optional[float]] = [None] * len(segments)
        if mode == "deep" and len(segments) <= 36 and sum(len(s.text) for s in segments) <= 4500:
            active = [s for s in segments if not s.excluded]
            scores = self.models.score_batch([s.text for s in active], model_lang, max_length=256)
            for s, score in zip(active, scores):
                sentence_model[s.seq - 1] = score

        for idx, seg in enumerate(segments):
            if seg.excluded:
                seg.p = 0.05
                seg.label = "U"
                seg.confidence = 0.9
                seg.evidence = []
                seg.features = {}
                continue
            f = segment_heuristic(seg.text, doc, seg.lang)
            z = f["heuristic_logit"]
            if model_lang == "zh":
                model_weight = 0.72
            elif model_lang == "en":
                model_weight = 0.58
            else:
                model_weight = 0.65

            sent_model = sentence_model[idx]
            if sent_model is not None:
                z = 0.60 * _logit(sent_model) + 0.24 * (_logit(doc_model) if doc_model else 0) + 0.16 * f["heuristic_logit"]
            elif doc_model is not None:
                z = model_weight * _logit(doc_model) + (1 - model_weight) * f["heuristic_logit"]
                z += 0.25 * (doc["uniformity"] - 0.5)
            seg.p = max(0.005, min(0.995, _sig(z)))
            seg.features = f
            seg.label = _label_for(seg.p, seg.text, f)
            seg.confidence = _clamp(0.52 + 0.22 * min(1.0, len(seg.text) / 80) + 0.18 * abs(seg.p - 0.5) * 2, 0.5, 0.95)
            evidence: List[str] = []
            if doc_model is not None and seg.p >= 0.72:
                evidence.append("ppl_low")
            if f["template_density"] >= 0.25:
                evidence.append("template_phrase")
            if f["ai_phrase_density"] >= 0.22:
                evidence.append("ai_phrase_density")
            if doc["uniformity"] >= 0.65:
                evidence.append("burstiness_low")
            if f["curvature"] >= 0.45:
                evidence.append("curvature_high")
            if f["translationese"] >= 0.25:
                evidence.append("translationese")
            if (metadata or {}).get("aigc_flag"):
                evidence.append("metadata_aigc")
            seg.evidence = evidence[:3] or (["uniform_style"] if seg.p >= 0.6 else ["human_markers"] if seg.p < 0.45 else [])

        active = [s for s in segments if not s.excluded]
        total_len = max(1, sum(len(s.text) for s in active))
        mean_p = sum(len(s.text) * s.p for s in active) / total_len
        max_p = max((s.p for s in active), default=0)
        r_high = sum(len(s.text) for s in active if s.p >= 0.8) / total_len
        std_p = (sum(len(s.text) * (s.p - mean_p) ** 2 for s in active) / total_len) ** 0.5
        z_doc = 0.82 * _logit(mean_p) + 0.30 * _logit(max_p) + 0.18 * _logit(max(0.02, r_high))
        if doc_model is not None:
            z_doc += 0.18 * _logit(doc_model)
        doc_p = _sig(z_doc)
        score = round(max(0.8, min(99.2, 100 * doc_p)), 1)
        if score >= 80:
            doc_label = "A"
        elif score >= 60:
            doc_label = "P" if doc["template_density"] >= 0.18 else "M"
        elif score >= 30:
            doc_label = "U"
        else:
            doc_label = "H"

        confidence = _clamp(0.58 + 0.24 * min(1.0, len(text) / 1000) + 0.10 * abs(doc_p - 0.5) * 2, 0.55, 0.95)
        half = 0.06 + 0.04 * (1 - confidence)
        ai_char_ratio = r_high
        excluded_chars = sum(len(s.text) for s in segments if s.excluded)

        mix = _language_mix(text, segments)
        signals = {
            "s1_classifier": round(doc_model, 4) if doc_model is not None else None,
            "s2_curvature": round(doc["curvature"], 4),
            "s3_binoculars": None,
            "s4_stylometry": round(_clamp(0.55 * doc["uniformity"] + 0.30 * doc["template_density"] + 0.15 * doc["lexical_diversity"]), 4),
            "s5_polish": round(_clamp(0.60 * doc["ai_phrase_density"] + 0.40 * doc["template_density"]), 4),
            "s6_metadata": 1.0 if (metadata or {}).get("aigc_flag") else (0.0 if metadata else None),
        }

        now = datetime.now(timezone.utc).astimezone().isoformat(timespec="seconds")
        return {
            "request_id": "req_" + hashlib.sha256(f"{text}{time.time()}".encode()).hexdigest()[:18].upper(),
            "status": "succeeded",
            "language": {"primary": primary, "mix": mix, "segments": len(segments)},
            "document": {
                "score": score,
                "label": doc_label,
                "verdict": LABEL_VERDICT[doc_label],
                "confidence": round(confidence, 3),
                "confidence_interval": [round(max(0, doc_p - half), 3), round(min(1, doc_p + half), 3)],
                "ai_char_ratio": round(ai_char_ratio, 4),
                "char_count": len(text),
                "excluded_chars": excluded_chars,
                "threshold_profile": "balanced",
            },
            "segments": [
                {
                    "seq": s.seq,
                    "paragraph_index": s.paragraph_index,
                    "start": s.start,
                    "end": s.end,
                    "text": s.text,
                    "text_hash": hashlib.sha256(s.text.encode("utf-8")).hexdigest(),
                    "lang": s.lang,
                    "label": s.label,
                    "ai_probability": round(s.p, 4),
                    "confidence": round(s.confidence, 3),
                    "excluded": s.excluded,
                    "evidence": s.evidence,
                    "features": {k: round(v, 4) for k, v in s.features.items()},
                }
                for s in segments
            ],
            "signals": signals,
            "model_version": VERSION,
            "engine": {
                "mode": mode,
                "models": {
                    "zh": self.models.available("zh"),
                    "en": self.models.available("en"),
                    "load_errors": self.models.load_errors,
                },
            },
            "latency_ms": int((time.time() - started) * 1000),
            "created_at": now,
        }


def _language_mix(text: str, segments: List[Segment]) -> Dict[str, float]:
    cjk = len(CJK_RE.findall(text))
    latin = len(LATIN_RE.findall(text))
    total = max(1, cjk + latin)
    zh = cjk / total
    en = latin / total
    if zh >= 0.85:
        return {"zh": round(zh, 2), "en": round(en, 2)}
    if en >= 0.85:
        return {"zh": round(zh, 2), "en": round(en, 2)}
    return {"zh": round(zh, 2), "en": round(en, 2)}
