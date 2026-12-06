"""长度分档策略层：按文本长度选择阈值，控制各档误报率。"""
import json, math
from pathlib import Path
from typing import Dict, Tuple, Optional

_HERE = Path(__file__).resolve().parent

BANDS = [(0, 100), (100, 300), (300, 800), (800, 10**9)]

def band_of(n: int) -> str:
    for lo, hi in BANDS:
        if lo <= n < hi:
            return f"{lo}-{hi if hi < 10**8 else 'inf'}"
    return "inf"

class Policy:
    def __init__(self, path: Optional[Path] = None) -> None:
        p = Path(path) if path else _HERE / "model_policy.json"
        self.data = json.loads(p.read_text(encoding="utf-8")) if p.exists() else None

    def threshold(self, n: int) -> float:
        if not self.data:
            return 44.0
        return float(self.data["bands"][band_of(n)]["threshold_score"])

    def decide(self, score: float, n: int) -> Tuple[str, str, float]:
        th = self.threshold(n)
        if score >= max(th + 16, 60): return "A", "ai", th
        if score >= th: return "U", "uncertain", th
        return "H", "human", th

    def explain(self, n: int) -> Dict[str, object]:
        if not self.data: return {}
        return {"band": band_of(n), **self.data["bands"][band_of(n)]}
