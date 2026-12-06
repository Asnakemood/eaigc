"""300 字以下短文本专用轴：长度归一 + 表层密度，抑制"短=像 AI"的伪信号。"""
import json, math, re
from pathlib import Path
from typing import Dict, Optional
import numpy as np
from .regularity import four_char_ratio, classical_density, zero_colloquial
from .learned import LearnedScorer

_HERE = Path(__file__).resolve().parent

class ShortText:
    def __init__(self, model: Optional[Path] = None) -> None:
        p = Path(model) if model else _HERE / "model_short.json"
        self.model = json.loads(p.read_text(encoding="utf-8")) if p.exists() else None
        self._learner = None

    @property
    def available(self) -> bool:
        return self.model is not None

    def features(self, text: str, stack: float, ppl32: float) -> list:
        n = len(text)
        sents = [s for s in re.split(r"[。！？；]", text) if len(s.strip()) >= 4]
        if self._learner is None:
            self._learner = LearnedScorer(_HERE / "model_v25.json")
        return [stack, ppl32, n / 300.0, len(sents),
                (np.mean([len(s) for s in sents]) / 60.0) if sents else 0.0,
                text.count("，") / max(n, 1) * 10, text.count("、") / max(n, 1) * 10,
                text.count("“") / max(n, 1) * 10, four_char_ratio(text),
                min(1.0, classical_density(text) / 3.0), zero_colloquial(text),
                self._regularity(text)]

    @staticmethod
    def _regularity(text: str) -> float:
        from .regularity import regularity
        return regularity(text)["score"]

    def score(self, text: str, stack: float, ppl32: float) -> Optional[Dict[str, float]]:
        if not self.model:
            return None
        x = np.array(self.features(text, stack, ppl32), dtype=float)
        z = (x - np.array(self.model["scaler_mean"])) / np.array(self.model["scaler_scale"])
        logit = float(np.dot(z, self.model["coef"]) + self.model["intercept"])
        p = 1.0 / (1.0 + math.exp(-logit))
        cal = self.model.get("cal")
        if cal:
            p = float(np.interp(p, np.array(cal["x"]), np.array(cal["y"])))
        return {"p_short": round(p, 4), "logit": round(logit, 3)}
