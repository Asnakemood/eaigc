from __future__ import annotations

import json
import random
import re
from pathlib import Path
from typing import Dict, List, Tuple

import numpy as np
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score

from .features import CJK
from .learned import LearnedScorer
from .train import FEATURES, chunk_answer, ece, featurize, load_corpus

EXTRA_DIR = Path("/tmp/corpus_add")


def doc_chunks(path: Path, rng: random.Random, take: int = 2, cap: int = 99999) -> List[str]:
    text = path.read_text(encoding="utf-8", errors="ignore")
    text = re.sub(r"```[\s\S]*?```", " ", text)
    text = re.sub(r"!\[[^\]]*\]\([^)]*\)", " ", text)
    docs = [d for d in re.split(r"\n\s*\n", text) if len(CJK.findall(d)) >= 90]
    out: List[str] = []
    for d in docs:
        out.extend(chunk_answer(d, rng, take=take))
        if len(out) >= cap:
            break
    return out[:cap]


def build(per_class: int = 5000, ood_ratio: float = 0.2, seed: int = 20261127) -> Dict[str, object]:
    rng = random.Random(seed)
    human, ai = load_corpus(Path("/tmp/hc3zh.jsonl"), per_class)
    ext_h: List[str] = []
    for name, cap in (("wiki_zh.txt", 6000), ("readmes.md", 800)):
        p = EXTRA_DIR / name
        if p.exists():
            ext_h.extend(doc_chunks(p, rng, take=2, cap=cap))
    rng.shuffle(ext_h)
    n_ood = int(len(ext_h) * ood_ratio)
    ood_h, train_h = ext_h[:n_ood], ext_h[n_ood:]

    Xh = featurize(human + train_h)
    Xa = featurize(ai)
    y = np.array([0] * len(human) + [0] * len(train_h) + [1] * len(ai))
    X = np.vstack([Xh, Xa])

    idx = np.arange(len(y))
    rng2 = np.random.default_rng(seed)
    rng2.shuffle(idx)
    X, y = X[idx], y[idx]
    mean, sd = X.mean(axis=0), X.std(axis=0)
    sd[sd < 1e-9] = 1.0
    Z = (X - mean) / sd

    folds = np.array_split(np.arange(len(y)), 5)
    oof = np.zeros(len(y))
    aucs = []
    for k in range(5):
        te = folds[k]
        tr = np.concatenate([folds[j] for j in range(5) if j != k])
        clf = LogisticRegression(C=1.0, max_iter=800, class_weight="balanced")
        clf.fit(Z[tr], y[tr])
        oof[te] = clf.predict_proba(Z[te])[:, 1]
        aucs.append(roc_auc_score(y[te], oof[te]))
    final = LogisticRegression(C=1.0, max_iter=800, class_weight="balanced")
    final.fit(Z, y)

    def predict(texts: List[str]) -> np.ndarray:
        Xe = featurize(texts)
        Ze = np.clip((Xe - mean) / sd, -4.0, 4.0)
        return final.predict_proba(Ze)[:, 1]

    ood_scores = predict(ood_h) if ood_h else np.array([])
    fpr05 = float((ood_scores >= 0.5).mean()) if len(ood_scores) else None
    fpr20 = float((ood_scores >= 0.2).mean()) if len(ood_scores) else None
    mean_ood = float(ood_scores.mean()) if len(ood_scores) else None

    base = LearnedScorer()
    base_scores = np.array([base._raw(t) for t in ood_h]) if base.available and ood_h else np.array([])
    base_fpr05 = float((base_scores >= 0.5).mean()) if len(base_scores) else None

    model = {
        "version": "eaigc-core-v2.2",
        "trained_on": "HC3-Chinese + Chinese Wikipedia (zh 20231101) + GitHub Chinese README",
        "n_human": len(human) + len(train_h),
        "n_ai": len(ai),
        "n_human_hc3": len(human),
        "n_human_extra": len(train_h),
        "n_ood_human": len(ood_h),
        "features": FEATURES,
        "mean": [round(float(v), 6) for v in mean],
        "sd": [round(float(v), 6) for v in sd],
        "coef": [round(float(v), 6) for v in final.coef_[0]],
        "intercept": round(float(final.intercept_[0]), 6),
        "cv_auc": [round(float(a), 4) for a in aucs],
        "auc_mean": round(float(np.mean(aucs)), 4),
        "auc_std": round(float(np.std(aucs)), 4),
        "ece_raw": round(ece(y, oof), 4),
        "ood_fpr_05": round(fpr05, 4) if fpr05 is not None else None,
        "ood_fpr_20": round(fpr20, 4) if fpr20 is not None else None,
        "ood_human_mean": round(mean_ood, 4) if mean_ood is not None else None,
        "baseline_v21_ood_fpr_05": round(base_fpr05, 4) if base_fpr05 is not None else None,
        "threshold_far1": 0.95,
        "threshold_far5": 0.80,
        "iso_x": base.model.get("iso_x") if base.model else [],
        "iso_y": base.model.get("iso_y") if base.model else [],
        "trained_at": "2026-11-27",
    }
    out = Path(__file__).resolve().parent / "model_v22.json"
    out.write_text(json.dumps(model, ensure_ascii=False, indent=1), encoding="utf-8")
    return model


if __name__ == "__main__":
    m = build()
    keys = ("n_human", "n_human_hc3", "n_human_extra", "n_ai", "auc_mean", "auc_std", "ece_raw",
            "ood_fpr_05", "ood_fpr_20", "ood_human_mean", "baseline_v21_ood_fpr_05")
    print(json.dumps({k: m[k] for k in keys}, ensure_ascii=False))
