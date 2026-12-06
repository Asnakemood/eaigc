"""v2.7 三轴推理：结构 stack + Qwen2.5 困惑度 + 文体规整度。"""
import json, math, os
from pathlib import Path
from typing import Dict, Optional
import numpy as np

_HERE = Path(__file__).resolve().parent

def _lg(p: float) -> float:
    p = max(1e-4, min(1 - 1e-4, p))
    return math.log(p / (1 - p))

def _interp(xs, ys, x: float):
    xs = np.asarray(xs, dtype=float); ys = np.asarray(ys, dtype=float)
    if len(xs) == 1:
        return float(ys[0])
    return float(np.interp(x, xs, ys))

class TriAxis:
    def sent_axis(self, text: str) -> Optional[float]:
        m = self.model or {}
        sm = m.get("sent")
        if not sm or len(text) < 400 or not self._load_lm():
            return None
        from .sent_ppl import SentencePPL
        sp = SentencePPL(lm=self._lm, tok=self._tok)
        f = sp.features(text)
        if not f:
            return None
        v = -f["s_ppl_low25"]
        return _interp(sm["iso_x"], sm["iso_y"], v)

    def __init__(self, model: Optional[Path] = None) -> None:
        if model:
            p = Path(model)
        else:
            v30 = _HERE / "model_v30.json"
            v29 = _HERE / "model_v29.json"
            v28 = _HERE / "model_v28.json"
            if v30.exists() and os.environ.get("EAIGC_V30", "0") == "1":
                p = v30
            else:
                p = v29 if v29.exists() else (v28 if v28.exists() else _HERE / "model_v27.json")
        self.model = json.loads(p.read_text(encoding="utf-8")) if p.exists() else None
        self._lm = None
        self._tok = None

    @property
    def available(self) -> bool:
        return self.model is not None

    def _load_lm(self):
        if self._lm is not None:
            return True
        d = os.environ.get("EAIGC_LM_DIR", str(_HERE.parent / "data" / "lm05"))
        if not Path(d).exists():
            return False
        import torch
        from transformers import AutoTokenizer, AutoModelForCausalLM
        torch.set_num_threads(int(os.environ.get("EAIGC_LM_THREADS", "4")))
        self._tok = AutoTokenizer.from_pretrained(d)
        self._lm = AutoModelForCausalLM.from_pretrained(d, dtype=torch.bfloat16).eval()
        return True

    def ppl(self, text: str, chunk: int = 420, ml: int = 200, max_chunks: int = 3) -> Optional[float]:
        if not self._load_lm():
            return None
        import torch
        cs = [text[i:i + chunk] for i in range(0, min(len(text), chunk * max_chunks), chunk)] or [text]
        vals = []
        with torch.inference_mode():
            for c in cs:
                e = self._tok([c], return_tensors="pt", truncation=True, max_length=ml)
                lg = self._lm(input_ids=e["input_ids"], attention_mask=e["attention_mask"]).logits
                lp = torch.log_softmax(lg[:, :-1, :], -1).gather(-1, e["input_ids"][:, 1:].unsqueeze(-1)).squeeze(-1)
                ms = e["attention_mask"][:, 1:].bool()
                vals.append(float(torch.exp((-(lp * ms).sum(1)) / ms.sum(1).clamp(min=1))))
        return float(np.mean(vals)) if vals else None

    def sent_ppls(self, sents):
        if not sents or not self._load_lm():
            return []
        import torch
        out = []
        with torch.inference_mode():
            for i in range(0, len(sents), 8):
                e = self._tok(sents[i:i + 8], return_tensors="pt", padding=True,
                              truncation=True, max_length=200)
                lg = self._lm(input_ids=e["input_ids"], attention_mask=e["attention_mask"]).logits
                lp = torch.log_softmax(lg[:, :-1, :], -1).gather(-1, e["input_ids"][:, 1:].unsqueeze(-1)).squeeze(-1)
                ms = e["attention_mask"][:, 1:].bool()
                out += [float(x) for x in torch.exp((-(lp * ms).sum(1)) / ms.sum(1).clamp(min=1))]
        return out

    def score(self, text: str, stack_prob: Optional[float] = None,
              reg: Optional[float] = None) -> Dict[str, Optional[float]]:
        if not self.model:
            return {}
        from .learned import LearnedScorer
        from .regularity import regularity
        m = self.model
        if stack_prob is None:
            stack_prob = LearnedScorer().score(text) or 0.0
        if reg is None:
            reg = regularity(text)["score"]
        logit3 = bool(m.get("features")) and len(m.get("w") or []) == 3 and "log_ppl32" in (m.get("features") or [])
        ml = 32 if (logit3 or len(text) < 300) else 200
        p_ppl = self.ppl(text, ml=ml)
        if logit3:
            z = m["w"][0] * float(stack_prob) + m["w"][1] * math.log(max(p_ppl or 1.0, 1e-3)) + m["w"][2] * float(reg) + m["b"]
            f = 1.0 / (1.0 + math.exp(-z))
            px = _interp(m["iso"]["stack_x"], m["iso"]["stack_y"], stack_prob)
            pr = _interp(m["iso"]["reg_x"], m["iso"]["reg_y"], reg)
            pp = 1.0 / (1.0 + math.exp(-(m["w"][1] * math.log(max(p_ppl or 1.0, 1e-3)) + m["b"] / 3.0)))
        elif p_ppl is not None and len(text) >= 300 and m.get("ppl_map32"):
            mp = m["ppl_map32"]
            p_ppl = math.exp((math.log(max(p_ppl, 1e-3)) - mp["b"]) / mp["a"])
        px = _interp(m["iso"]["stack_x"], m["iso"]["stack_y"], stack_prob)
        pr = _interp(m["iso"]["reg_x"], m["iso"]["reg_y"], reg)
        if not logit3:
            pp = _interp(m["iso"]["ppl_x"], m["iso"]["ppl_y"], -p_ppl) if p_ppl is not None else pr
        if logit3:
            pass
        elif m.get("fusion", {}).get("mode") == "noisy_or":
            k = m["fusion"]["k"]
            f = 1.0 - (1 - px) ** k[0] * (1 - pp) ** k[1] * (1 - pr) ** k[2]
        else:
            z = m["w"][0] * _lg(px) + m["w"][1] * _lg(pp) + m["w"][2] * _lg(pr) + m["b"]
            f = 1.0 / (1.0 + math.exp(-z))
        p_short = None
        if len(text) < 300:
            try:
                from .short_text import ShortText
                st = ShortText()
                if st.available:
                    raw32 = round(math.exp((math.log(max(p_ppl, 1e-3)) - m["ppl_map32"]["b"]) / m["ppl_map32"]["a"]), 3) if (p_ppl and m.get("ppl_map32")) else (p_ppl or 0.0)
                    sc = st.score(text, stack_prob, p_ppl if p_ppl else 0.0)
                    if sc:
                        p_short = sc["p_short"]
                        f = 1.0 - (1.0 - f) * (1.0 - p_short) ** 0.3
                        f = max(f, 0.85 * p_short)
            except Exception:
                p_short = None
        sent = self.sent_axis(text)
        if sent is not None:
            f = 1.0 - (1.0 - f) * (1.0 - sent) ** m.get("sent", {}).get("k", 0.35)
        return {"fused": round(f, 4), "score": round(max(0.6, min(99.2, f * 100)), 1), "p_sent": round(sent, 4) if sent is not None else None,
                "stack_prob": round(float(stack_prob), 4), "regularity": round(float(reg), 4),
                "ppl": round(p_ppl, 2) if p_ppl is not None else None,
                "p_stack": round(float(px), 4), "p_reg": round(float(pr), 4), "p_ppl": round(float(pp), 4), "p_short": p_short}
