from __future__ import annotations

import json
import math
from pathlib import Path
from typing import Dict, List, Optional

import numpy as np

from .features import document_features


class LearnedScorer:
    def __init__(self, path: Optional[Path] = None) -> None:
        self.path = Path(path) if path else Path(__file__).resolve().parent / "model_v21.json"
        self.model: Optional[Dict[str, object]] = None
        if self.path.exists():
            try:
                self.model = json.loads(self.path.read_text(encoding="utf-8"))
            except Exception:
                self.model = None

    @property
    def available(self) -> bool:
        return self.model is not None

    def _raw(self, text: str) -> Optional[float]:
        if not self.model:
            return None
        if self.model.get("mode") == "stacked":
            return self._raw_stacked(text)
        f = document_features(text)
        f.pop("_template_codes", None)
        names: List[str] = self.model["features"]
        mean = np.asarray(self.model["mean"], dtype=np.float64)
        sd = np.asarray(self.model["sd"], dtype=np.float64)
        coef = np.asarray(self.model["coef"], dtype=np.float64)
        x = np.asarray([float(f.get(n, 0.0)) for n in names], dtype=np.float64)
        z = (x - mean) / sd
        z = np.clip(z, -4.0, 4.0)
        return float(1.0 / (1.0 + math.exp(-(float(coef @ z) + float(self.model["intercept"]))))) + 0.0

    def _raw_stacked(self, text: str) -> float:
        f = document_features(text)
        f.pop("_template_codes", None)
        probs = []
        for m in self.model["feature_maps"]:
            v = float(f.get(m["name"], 0.0)) * float(m["dir"])
            xs, ys = m["x"], m["y"]
            if not xs:
                probs.append(0.5)
                continue
            if len(xs) == 1:
                probs.append(float(ys[0]))
                continue
            probs.append(float(np.interp(v, np.asarray(xs), np.asarray(ys))))
        p = np.clip(np.asarray(probs), 1e-3, 1 - 1e-3)
        z = np.log(p / (1 - p))
        coef = np.asarray(self.model["stack_coef"], dtype=np.float64)
        return float(1.0 / (1.0 + math.exp(-(float(coef @ z) + float(self.model["stack_intercept"])))))

    def feature_probabilities(self, text: str) -> Dict[str, float]:
        if not self.model or self.model.get("mode") != "stacked":
            return {}
        f = document_features(text)
        f.pop("_template_codes", None)
        out = {}
        for m in self.model["feature_maps"]:
            v = float(f.get(m["name"], 0.0)) * float(m["dir"])
            xs, ys = m["x"], m["y"]
            out[m["name"]] = round(float(np.interp(v, np.asarray(xs), np.asarray(ys))) if len(xs) > 1 else 0.5, 4)
        return out

    def score(self, text: str) -> Optional[float]:
        p = self._raw(text)
        if p is None:
            return None
        return 0.62 * self._iso(p) + 0.38 * p

    def _iso(self, p: float) -> float:
        xs = self.model.get("iso_x") or []
        ys = self.model.get("iso_y") or []
        if not xs or not ys:
            return p
        if p <= xs[0]:
            return max(1e-4, min(0.999, ys[0]))
        if p >= xs[-1]:
            return max(1e-4, min(0.999, ys[-1]))
        for i in range(1, len(xs)):
            if p <= xs[i]:
                x0, x1, y0, y1 = xs[i - 1], xs[i], ys[i - 1], ys[i]
                if x1 - x0 <= 1e-12:
                    return max(1e-4, min(0.999, y1))
                t = (p - x0) / (x1 - x0)
                return max(1e-4, min(0.999, y0 + t * (y1 - y0)))
        return p

    def features(self, text: str) -> Dict[str, float]:
        f = document_features(text)
        f.pop("_template_codes", None)
        return f

    def top_contributions(self, text: str, k: int = 8) -> List[Dict[str, float]]:
        if not self.model:
            return []
        if self.model.get("mode") == "stacked":
            probs = self.feature_probabilities(text)
            coefs = {m["name"]: float(m.get("w", 0.0)) for m in self.model["feature_maps"]}
            vals = [{"feature": n, "z": round(float(p), 3), "weight": coefs.get(n, 0.0),
                     "contrib": round((float(p) - 0.5) * 2 * coefs.get(n, 0.0), 3)} for n, p in probs.items()]
            vals.sort(key=lambda d: -abs(d["contrib"]))
            return vals[:k]
        f = self.features(text)
        names: List[str] = self.model["features"]
        mean = np.asarray(self.model["mean"], dtype=np.float64)
        sd = np.asarray(self.model["sd"], dtype=np.float64)
        coef = np.asarray(self.model["coef"], dtype=np.float64)
        vals = []
        for n, m, s, c in zip(names, mean, sd, coef):
            z = float(np.clip((float(f.get(n, 0.0)) - m) / s, -4.0, 4.0))
            vals.append({"feature": n, "z": round(z, 3), "weight": round(float(c), 4), "contrib": round(z * float(c), 3)})
        vals.sort(key=lambda d: -abs(d["contrib"]))
        return vals[:k]
