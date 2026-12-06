from __future__ import annotations

import json
from pathlib import Path
from typing import Dict, List

import numpy as np
from sklearn.isotonic import IsotonicRegression
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score

from .train import FEATURES, ece, featurize

DATA = Path("/tmp/eaigc_dataset/samples.jsonl")


def load() -> List[Dict[str, object]]:
    rows = []
    with DATA.open(encoding="utf-8") as f:
        for line in f:
            rows.append(json.loads(line))
    return rows


def run(seed: int = 20261128) -> Dict[str, object]:
    rows = load()
    X = featurize([r["text"] for r in rows])
    y = np.array([int(r["label"]) for r in rows])
    dom = [r["domain"] for r in rows]

    rng = np.random.default_rng(seed)
    fold_assign = np.zeros(len(y), dtype=int)
    for cls in (0, 1):
        idx = np.where(y == cls)[0]
        rng.shuffle(idx)
        fold_assign[idx] = np.arange(len(idx)) % 5

    mean, sd = X.mean(axis=0), X.std(axis=0)
    sd[sd < 1e-9] = 1.0
    Z = np.clip((X - mean) / sd, -4.0, 4.0)

    oof = np.zeros(len(y))
    aucs = []
    for k in range(5):
        te = fold_assign == k
        tr = ~te
        clf = LogisticRegression(C=1.0, max_iter=1000, class_weight="balanced")
        clf.fit(Z[tr], y[tr])
        oof[te] = clf.predict_proba(Z[te])[:, 1]
        aucs.append(roc_auc_score(y[te], oof[te]))

    iso = IsotonicRegression(out_of_bounds="clip", y_min=1e-4, y_max=0.999)
    iso.fit(oof, y)
    cal = np.clip(iso.predict(oof), 1e-4, 0.999)

    per_dom = {}
    for d in sorted(set(dom)):
        m = np.array([x == d for x in dom])
        if m.sum() < 60 or len(set(y[m])) < 2:
            continue
        per_dom[d] = {
            "n": int(m.sum()),
            "auc": round(float(roc_auc_score(y[m], cal[m])), 4),
            "human_fpr05": round(float((cal[m & (y == 0)] >= 0.5).mean()), 4),
            "ai_tpr05": round(float((cal[m & (y == 1)] >= 0.5).mean()), 4),
        }

    holdout = fold_assign == 0
    hm = holdout & (y == 0)
    am = holdout & (y == 1)

    model = {
        "version": "eaigc-core-v2.3",
        "trained_on": "20,000 unified samples: HC3-Chinese + zh Wikipedia + GitHub README",
        "n_total": len(y),
        "n_human": int((y == 0).sum()),
        "n_ai": int((y == 1).sum()),
        "features": FEATURES,
        "mean": [round(float(v), 6) for v in mean],
        "sd": [round(float(v), 6) for v in sd],
        "coef": [round(float(v), 6) for v in LogisticRegression(C=1.0, max_iter=1000, class_weight="balanced").fit(Z, y).coef_[0]],
        "intercept": round(float(LogisticRegression(C=1.0, max_iter=1000, class_weight="balanced").fit(Z, y).intercept_[0]), 6),
        "cv_auc": [round(float(a), 4) for a in aucs],
        "auc_mean": round(float(np.mean(aucs)), 4),
        "auc_std": round(float(np.std(aucs)), 4),
        "ece_raw": round(ece(y, oof), 4),
        "ece_calibrated": round(ece(y, cal), 4),
        "holdout_human_fpr05": round(float((cal[hm] >= 0.5).mean()), 4),
        "holdout_ai_tpr05": round(float((cal[am] >= 0.5).mean()), 4),
        "holdout_human_mean": round(float(cal[hm].mean()), 4),
        "holdout_ai_mean": round(float(cal[am].mean()), 4),
        "per_domain": per_dom,
        "iso_x": [round(float(v), 6) for v in iso.X_thresholds_],
        "iso_y": [round(float(v), 6) for v in iso.y_thresholds_],
        "threshold_far1": 0.95,
        "threshold_far5": 0.78,
        "trained_at": "2026-11-28",
    }
    out = Path(__file__).resolve().parent / "model_v23.json"
    out.write_text(json.dumps(model, ensure_ascii=False, indent=1), encoding="utf-8")
    return model


if __name__ == "__main__":
    m = run()
    keys = ("n_total", "auc_mean", "auc_std", "ece_calibrated", "holdout_human_fpr05",
            "holdout_ai_tpr05", "holdout_human_mean", "holdout_ai_mean")
    print(json.dumps({k: m[k] for k in keys}, ensure_ascii=False))
    print(json.dumps(m["per_domain"], ensure_ascii=False))
