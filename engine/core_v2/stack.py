from __future__ import annotations

import json
import os
from pathlib import Path
from typing import Dict, List, Tuple

import numpy as np
from sklearn.isotonic import IsotonicRegression
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score

from .dataset import build
from .train import FEATURES, ece, featurize

DATA = Path(os.environ.get("EAIGC_DATA", "/tmp/eaigc_dataset/samples.jsonl"))
EPS = 1e-3


def load_rows(path: Path = DATA) -> List[Dict[str, object]]:
    if not path.exists():
        build()
    rows = []
    with path.open(encoding="utf-8") as f:
        for line in f:
            rows.append(json.loads(line))
    return rows


def logit(p: np.ndarray) -> np.ndarray:
    p = np.clip(p, EPS, 1 - EPS)
    return np.log(p / (1 - p))


def sigmoid(z: np.ndarray) -> np.ndarray:
    return 1.0 / (1.0 + np.exp(-z))


def fit_feature_maps(X: np.ndarray, y: np.ndarray, feats: List[str]) -> List[Dict[str, object]]:
    maps = []
    for j, name in enumerate(feats):
        x = X[:, j]
        if np.allclose(x.std(), 0.0):
            maps.append({"name": name, "dir": 1, "x": [], "y": [], "auc": 0.5, "w": 0.0})
            continue
        auc_pos = roc_auc_score(y, x)
        d = 1 if auc_pos >= 0.5 else -1
        auc = max(auc_pos, 1 - auc_pos)
        xo = x * d
        iso = IsotonicRegression(out_of_bounds="clip", y_min=EPS, y_max=1 - EPS)
        iso.fit(xo, y)
        xs = [float(v) for v in iso.X_thresholds_[:: max(1, len(iso.X_thresholds_) // 40)]]
        ys = [float(v) for v in iso.y_thresholds_[:: max(1, len(iso.y_thresholds_) // 40)]]
        if xs[-1] != float(xo.max()):
            xs.append(float(xo.max()))
            ys.append(float(iso.predict([xo.max()])[0]))
        maps.append({"name": name, "dir": d, "x": [round(v, 5) for v in xs],
                     "y": [round(v, 5) for v in ys], "auc": round(float(auc), 4), "w": 0.0})
    return maps


def apply_map(m: Dict[str, object], values: np.ndarray) -> np.ndarray:
    xs = np.asarray(m["x"], dtype=np.float64)
    ys = np.asarray(m["y"], dtype=np.float64)
    v = values * float(m["dir"])
    if xs.size == 0:
        return np.full(values.shape, 0.5)
    if xs.size == 1:
        return np.full(values.shape, float(ys[0]))
    out = np.interp(v, xs, ys)
    return np.clip(out, EPS, 1 - EPS)


def feature_prob_matrix(X: np.ndarray, maps: List[Dict[str, object]]) -> np.ndarray:
    cols = [apply_map(m, X[:, j]) for j, m in enumerate(maps)]
    return np.vstack(cols).T


def build_stack(seed: int = 20261129) -> Dict[str, object]:
    rows = load_rows()
    X = featurize([r["text"] for r in rows])
    y = np.array([int(r["label"]) for r in rows])
    dom = np.array([r["domain"] for r in rows], dtype=object)
    folds = np.zeros(len(y), dtype=int)
    rng = np.random.default_rng(seed)
    for cls in (0, 1):
        idx = np.where(y == cls)[0]
        rng.shuffle(idx)
        folds[idx] = np.arange(len(idx)) % 5

    oof = np.zeros(len(y))
    per_fold_auc = []
    for k in range(5):
        te, tr = folds == k, folds != k
        maps = fit_feature_maps(X[tr], y[tr], FEATURES)
        P_tr = logit(feature_prob_matrix(X[tr], maps))
        P_te = logit(feature_prob_matrix(X[te], maps))
        clf = LogisticRegression(C=0.5, max_iter=1200, class_weight="balanced")
        clf.fit(P_tr, y[tr])
        oof[te] = clf.predict_proba(P_te)[:, 1]
        per_fold_auc.append(roc_auc_score(y[te], oof[te]))

    iso = IsotonicRegression(out_of_bounds="clip", y_min=EPS, y_max=1 - EPS)
    iso.fit(oof, y)
    cal = np.clip(iso.predict(oof), EPS, 1 - EPS)

    maps_full = fit_feature_maps(X, y, FEATURES)
    P_full = logit(feature_prob_matrix(X, maps_full))
    clf_full = LogisticRegression(C=0.5, max_iter=1200, class_weight="balanced")
    clf_full.fit(P_full, y)
    coef = clf_full.coef_[0]

    dom_stats = {}
    for d in sorted(set(dom)):
        m = dom == d
        if m.sum() < 80:
            continue
        pred = cal[m]
        emp = y[m].mean()
        base = pred.mean()
        off = float(np.log(max(emp, 1e-3) / max(1 - emp, 1e-3)) - np.log(max(base, 1e-3) / max(1 - base, 1e-3)))
        dom_stats[d] = {"n": int(m.sum()), "offset": round(0.5 * off, 4),
                        "auc": round(float(roc_auc_score(y[m], pred)), 4),
                        "fpr05": round(float((cal[m & (y == 0)] >= 0.5).mean()), 4),
                        "tpr05": round(float((cal[m & (y == 1)] >= 0.5).mean()), 4)}

    overall = {
        "auc": round(float(np.mean(per_fold_auc)), 4),
        "auc_std": round(float(np.std(per_fold_auc)), 4),
        "ece_raw": round(ece(y, oof), 4),
        "ece_calibrated": round(ece(y, cal), 4),
        "fpr05": round(float((cal[y == 0] >= 0.5).mean()), 4),
        "tpr05": round(float((cal[y == 1] >= 0.5).mean()), 4),
        "human_mean": round(float(cal[y == 0].mean()), 4),
        "ai_mean": round(float(cal[y == 1].mean()), 4),
    }

    for m, c in zip(maps_full, coef):
        m["w"] = round(float(c), 4)

    model = {
        "version": os.environ.get("EAIGC_VERSION", "eaigc-core-v2.4"),
        "mode": "stacked",
        "trained_on": "20,000 samples; per-feature isotonic probability + logistic stacker",
        "n_total": int(len(y)),
        "features": FEATURES,
        "feature_maps": maps_full,
        "stack_coef": [round(float(v), 5) for v in coef],
        "stack_intercept": round(float(clf_full.intercept_[0]), 5),
        "iso_x": [round(float(v), 6) for v in iso.X_thresholds_],
        "iso_y": [round(float(v), 6) for v in iso.y_thresholds_],
        "domain_offsets": dom_stats,
        "overall": overall,
        "cv_auc": [round(float(a), 4) for a in per_fold_auc],
        "trained_at": "2026-11-29",
    }
    stress_path = Path("/tmp/eaigc_dataset/en_stress.jsonl")
    if stress_path.exists():
        srows = [json.loads(l) for l in stress_path.open(encoding="utf-8")]
        XS = featurize([r["text"] for r in srows])
        PS = logit(feature_prob_matrix(XS, maps_full))
        raw_s = sigmoid(PS @ coef + float(clf_full.intercept_[0]))
        cal_s = np.clip(iso.predict(raw_s), EPS, 1 - EPS)
        ys = np.array([int(r["label"]) for r in srows])
        model["en_stress"] = {
            "n": int(len(ys)),
            "auc": round(float(roc_auc_score(ys, cal_s)), 4),
            "human_fpr05": round(float((cal_s[ys == 0] >= 0.5).mean()), 4),
            "ai_tpr05": round(float((cal_s[ys == 1] >= 0.5).mean()), 4),
            "human_mean": round(float(cal_s[ys == 0].mean()), 4),
            "ai_mean": round(float(cal_s[ys == 1].mean()), 4),
        }
    out = Path(__file__).resolve().parent / os.environ.get("EAIGC_MODEL_OUT", "model_v24.json")
    out.write_text(json.dumps(model, ensure_ascii=False, indent=1), encoding="utf-8")
    return model


if __name__ == "__main__":
    m = build_stack()
    print(json.dumps(m["overall"], ensure_ascii=False))
    top = sorted(m["feature_maps"], key=lambda d: -abs(d["w"]))[:8]
    print(json.dumps([(d["name"], d["auc"], d["w"]) for d in top], ensure_ascii=False))
    print(json.dumps(m["domain_offsets"], ensure_ascii=False)[:600])
