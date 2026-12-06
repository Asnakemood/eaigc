from __future__ import annotations

import json
import math
import random
import re
from pathlib import Path
from typing import Dict, List, Tuple

import numpy as np
from sklearn.isotonic import IsotonicRegression
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score, roc_curve

from .features import CJK, SPEC, document_features, split_sentences

ZH_SOURCES = {"baike", "open_qa", "nlpcc_dbqa", "psychology", "medicine", "finance", "law"}
CHUNK_MIN, CHUNK_MAX, HARD_MIN = 90, 240, 45


def chunk_answer(text: str, rng: random.Random, take: int = 2) -> List[str]:
    text = re.sub(r"\s+", "", text)
    if len(CJK.findall(text)) < HARD_MIN:
        return []
    spans = split_sentences(text)
    if not spans:
        return []
    out: List[str] = []
    buf_a = None
    buf_b = 0
    for a, b in spans:
        if buf_a is None:
            buf_a, buf_b = a, b
        buf_b = b
        if buf_b - buf_a >= CHUNK_MIN:
            out.append(text[buf_a:buf_b])
            buf_a, buf_b = None, 0
        if len(out) >= 8:
            break
    if buf_a is not None and buf_b - buf_a >= HARD_MIN:
        out.append(text[buf_a:buf_b])
    usable = [c for c in out if CHUNK_MIN <= len(CJK.findall(c)) <= CHUNK_MAX + 80]
    if len(usable) <= take:
        return usable
    return rng.sample(usable, take)


def load_corpus(path: Path, per_class: int = 6000, seed: int = 20261126) -> Tuple[List[str], List[str]]:
    rng = random.Random(seed)
    human: List[str] = []
    ai: List[str] = []
    with path.open(encoding="utf-8") as f:
        for line in f:
            try:
                d = json.loads(line)
            except Exception:
                continue
            if d.get("source") not in ZH_SOURCES:
                continue
            for h in d.get("human_answers") or []:
                txt = h.get("text", "") if isinstance(h, dict) else str(h)
                human.extend(chunk_answer(txt, rng))
            for a in d.get("chatgpt_answers") or []:
                txt = a.get("text", "") if isinstance(a, dict) else str(a)
                ai.extend(chunk_answer(txt, rng))
            if len(human) >= per_class * 2 and len(ai) >= per_class * 2:
                break
    rng.shuffle(human)
    rng.shuffle(ai)
    return human[:per_class], ai[:per_class]


FEATURES = [k for k, v in SPEC.items() if v != 0.0]


def featurize(texts: List[str]) -> np.ndarray:
    rows = []
    for t in texts:
        f = document_features(t)
        f.pop("_template_codes", None)
        rows.append([float(f.get(k, 0.0)) for k in FEATURES])
    return np.asarray(rows, dtype=np.float64)


def ece(y: np.ndarray, p: np.ndarray, bins: int = 10) -> float:
    idx = np.argsort(p)
    total = 0.0
    for chunk in np.array_split(idx, bins):
        if len(chunk) == 0:
            continue
        total += abs(y[chunk].mean() - p[chunk].mean()) * len(chunk) / len(y)
    return float(total)


def train(corpus: Path, out: Path, per_class: int = 6000, folds: int = 5) -> Dict[str, object]:
    human, ai = load_corpus(corpus, per_class)
    X = featurize(human + ai)
    y = np.array([0] * len(human) + [1] * len(ai))
    idx = np.arange(len(y))
    rng = np.random.default_rng(20261126)
    rng.shuffle(idx)
    X, y = X[idx], y[idx]

    mean = X.mean(axis=0)
    sd = X.std(axis=0)
    sd[sd < 1e-9] = 1.0
    Z = (X - mean) / sd

    fold = np.array_split(np.arange(len(y)), folds)
    oof = np.zeros(len(y))
    aucs = []
    for k in range(folds):
        te = fold[k]
        tr = np.concatenate([fold[j] for j in range(folds) if j != k])
        clf = LogisticRegression(C=1.0, max_iter=800, class_weight="balanced")
        clf.fit(Z[tr], y[tr])
        oof[te] = clf.predict_proba(Z[te])[:, 1]
        aucs.append(roc_auc_score(y[te], oof[te]))

    iso = IsotonicRegression(out_of_bounds="clip", y_min=1e-4, y_max=0.999)
    iso.fit(oof, y)
    cal = iso.predict(oof)
    final = LogisticRegression(C=1.0, max_iter=800, class_weight="balanced")
    final.fit(Z, y)
    w = final.coef_[0]
    b = float(final.intercept_[0])

    fpr, tpr, thr = roc_curve(y, cal)
    far1 = float(thr[np.searchsorted(fpr, 0.01)]) if (fpr <= 0.01).any() else 1.0
    far5 = float(thr[np.searchsorted(fpr, 0.05)]) if (fpr <= 0.05).any() else 1.0

    model = {
        "version": "eaigc-core-v2.1",
        "trained_on": "HC3-Chinese (baike/open_qa/nlpcc_dbqa/psychology/medicine/finance/law) + ChatGPT answers",
        "n_human": len(human),
        "n_ai": len(ai),
        "features": FEATURES,
        "mean": [round(float(v), 6) for v in mean],
        "sd": [round(float(v), 6) for v in sd],
        "coef": [round(float(v), 6) for v in w],
        "intercept": round(b, 6),
        "cv_auc": [round(float(a), 4) for a in aucs],
        "auc_mean": round(float(np.mean(aucs)), 4),
        "auc_std": round(float(np.std(aucs)), 4),
        "ece_raw": round(ece(y, oof), 4),
        "ece_calibrated": round(ece(y, cal), 4),
        "iso_x": [round(float(v), 6) for v in iso.X_thresholds_],
        "iso_y": [round(float(v), 6) for v in iso.y_thresholds_],
        "threshold_far1": round(far1, 4),
        "threshold_far5": round(far5, 4),
    }
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(model, ensure_ascii=False, indent=1), encoding="utf-8")
    return model


if __name__ == "__main__":
    m = train(Path("/tmp/hc3zh.jsonl"), Path(__file__).resolve().parent / "model_v21.json")
    print(json.dumps({k: m[k] for k in ("n_human", "n_ai", "auc_mean", "auc_std", "ece_raw", "ece_calibrated", "threshold_far1", "threshold_far5")}, ensure_ascii=False))
