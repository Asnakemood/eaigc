"""逐句疑似度标注：句级 PPL + 表层密度 → 概率 → 高/中/低档位。"""
import json, math, re
from pathlib import Path
from typing import Dict, List, Optional
import numpy as np

_HERE = Path(__file__).resolve().parent
_SPLIT = re.compile(r"(?<=[。！？；!?;])")

def split_sentences(text: str) -> List[str]:
    out = []
    for s in _SPLIT.split(text.replace("\n", "。")):
        s = s.strip()
        if len(s) >= 6:
            out.append(s)
    return out

def band(p: float) -> str:
    if p >= 0.62: return "高"
    if p >= 0.42: return "中"
    return "低"

class SentenceScanner:
    def __init__(self, tri=None) -> None:
        self.tri = tri
        for name in ("model_sent3.json", "model_sent.json"):
            p = _HERE / name
            if p.exists():
                self.model = json.loads(p.read_text(encoding="utf-8"))
                break
        else:
            self.model = None
        self._learner = None

    def _stack(self, s: str) -> float:
        if self._learner is None:
            from .learned import LearnedScorer
            self._learner = LearnedScorer(_HERE / "model_v25.json")
        try:
            return float(self._learner.score(s) or 0.0)
        except Exception:
            return 0.0

    def _feat(self, s: str, ppl: float) -> List[float]:
        from .regularity import four_char_ratio, classical_density
        n = len(s)
        return [ppl, self._stack(s), n / 80.0, s.count("，") / max(n, 1) * 10, s.count("；") * 1.0,
                s.count("、") * 1.0, s.count("“") * 1.0, s.count("—") * 1.0,
                four_char_ratio(s), min(1.0, classical_density(s) / 3.0),
                len(re.findall(r"[0-9]", s)), n]

    def scan(self, text: str) -> List[Dict[str, object]]:
        if not self.model:
            return []
        ss = split_sentences(text)
        if not ss:
            return []
        ppls = self.tri.sent_ppls(ss) if self.tri is not None else []
        if len(ppls) != len(ss):
            ppls = [0.0] * len(ss)
        M = np.array(self.model["mean"]); S = np.array(self.model["scale"]); W = np.array(self.model["coef"])
        out = []
        for s, p in zip(ss, ppls):
            x = np.array(self._feat(s, p), dtype=float)
            z = (x - M) / S
            prob = 1.0 / (1.0 + math.exp(-(float(np.dot(z, W)) + self.model["intercept"])))
            out.append({"text": s, "chars": len(s), "ppl": round(float(p), 2),
                        "suspicion": round(prob, 4), "suspicion_100": round(prob * 100, 1), "band": band(prob)})
        return out
