"""句级 PPL 滑窗：逐句困惑度统计，捕捉"句内过于顺滑"的局部 AI 痕迹。"""
import json, math, os, re
from pathlib import Path
from typing import Dict, List, Optional
import numpy as np

_SENT = re.compile(r"(?<=[。！？；!?;])\s*")

class SentencePPL:
    """复用 TriAxis 的模型实例，避免重复占用内存。"""
    def __init__(self, lm=None, tok=None):
        self._lm = lm
        self._tok = tok

    def _ensure(self):
        if self._lm is not None:
            return True
        d = os.environ.get("EAIGC_LM_DIR", "/tmp/qwen15")
        if not Path(d).exists():
            return False
        import torch
        from transformers import AutoTokenizer, AutoModelForCausalLM
        torch.set_num_threads(int(os.environ.get("EAIGC_LM_THREADS", "4")))
        self._tok = AutoTokenizer.from_pretrained(d)
        self._lm = AutoModelForCausalLM.from_pretrained(d, dtype=torch.bfloat16).eval()
        return True

    def sentences(self, text: str, lo: int = 8, hi: int = 160) -> List[str]:
        out = []
        for s in _SENT.split(text.replace("\n", "。")):
            s = s.strip()
            if lo <= len(s) <= hi:
                out.append(s)
        return out

    def ppls(self, sents: List[str], ml: int = 128) -> List[float]:
        if not sents or not self._ensure():
            return []
        import torch
        res = []
        with torch.inference_mode():
            for i in range(0, len(sents), 8):
                e = self._tok(sents[i:i + 8], return_tensors="pt", padding=True,
                             truncation=True, max_length=ml)
                lg = self._lm(input_ids=e["input_ids"], attention_mask=e["attention_mask"]).logits
                lp = torch.log_softmax(lg[:, :-1, :], -1).gather(-1, e["input_ids"][:, 1:].unsqueeze(-1)).squeeze(-1)
                ms = e["attention_mask"][:, 1:].bool()
                res += [float(x) for x in torch.exp((-(lp * ms).sum(1)) / ms.sum(1).clamp(min=1))]
        return res

    def features(self, text: str) -> Dict[str, float]:
        ss = self.sentences(text)
        P = self.ppls(ss)
        if len(P) < 4:
            return {}
        P = np.array(P, dtype=float)
        k = max(1, len(P) // 4)
        low = float(np.mean(np.sort(P)[:k]))
        return {"n_sent": float(len(P)), "s_ppl_mean": float(np.mean(P)),
                "s_ppl_low25": low, "s_ppl_min": float(np.min(P)),
                "s_ppl_cv": float(np.std(P) / max(np.mean(P), 1e-6)),
                "s_ppl_fast_ratio": float(np.mean(P < 0.55 * np.mean(P)))}
