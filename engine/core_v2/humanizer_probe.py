"""改写痕迹探针：检测"被 Humanizer 洗过"的 AI 文本（高 stack + 高 PPL 的背离组合）。"""
import math

def probe(stack_prob: float, ppl_raw: float, ppl_ref_ai: float = 25.6, ppl_ref_hu: float = 90.5) -> float:
    if not stack_prob or ppl_raw <= 0:
        return 0.0
    ppl_pos = (ppl_raw - ppl_ref_ai) / max(ppl_ref_hu - ppl_ref_ai, 1e-6)
    ppl_pos = max(0.0, min(1.0, ppl_pos))
    return round(stack_prob * ppl_pos, 4)
