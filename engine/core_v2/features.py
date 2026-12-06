from __future__ import annotations

import json
import math
import re
import statistics
from dataclasses import dataclass, field
from pathlib import Path
from typing import Dict, Iterable, List, Optional, Sequence, Tuple

CJK = re.compile(r"[\u4e00-\u9fff]")
CJK_RUN = re.compile(r"[\u4e00-\u9fa5]+")
SENT_END = re.compile(r"[。！？!?…]+[”’」』）)]?|[；;]")
WS = re.compile(r"[ \t\u3000\u00a0]+")

CONNECTIVES = [
    "因此", "然而", "但是", "而且", "并且", "此外", "同时", "从而", "进而", "由此",
    "综上所述", "总而言之", "换言之", "换句话说", "也就是说", "不仅如此", "值得注意的是",
    "首先", "其次", "再次", "最后", "一方面", "另一方面", "总之", "可见", "不难发现",
    "基于此", "在此基础上", "与此同时", "相比之下", "与之相对", "综上", "总之而言",
]
ENUMERATORS = re.compile(
    r"(?:第[一二三四五六七八九十]+[，、：:]|第[一二三四五六七八九十]+步|第[一二三四五六七八九十]+层|"
    r"其[一二三四五六七八九]|首先|其次|再次|最后|一是|二是|三是)"
)
BOOSTERS = ["显著", "极大", "极大程度", "深刻", "充分", "进一步", "大幅", "全面提升", "高度", "彻底", "完全", "关键", "核心", "至关重要", "不可或缺", "毋庸置疑", "毫无疑问"]
HEDGES = ["一定程度上", "某种意义", "可以说", "较为", "相对", "总体而言", "一般而言", "通常", "往往", "可能"]
COLLOQUIAL = ["啊", "呢", "吧", "挺", "特别", "大家", "咱们", "其实", "反正", "比如", "你看", "别急", "对不对", "是不是"]
WRITTEN_FORMAL = ["旨在", "予以", "加以", "进行", "予以阐述", "予以论证", "予以说明", "就此而言", "据此", "上述", "该", "其", "之"]
EVIDENTIAL = ["历史表明", "由此可见", "本质上", "反映", "折射", "体现", "说明", "证明", "意味着", "标志着"]

TEMPLATE_PATTERNS: List[Tuple[str, str]] = [
    (r"随着[^。]{2,24}(?:的发展|进步|推进|深化|普及)", "tpl_with"),
    (r"在[^。]{2,20}的(?:背景|语境|框架|视角)下", "tpl_context"),
    (r"不仅[^。]{2,40}(?:而且|更是|还|也)", "tpl_notonly"),
    (r"既是[^。]{2,30}也是", "tpl_both"),
    (r"从[^。]{2,10}角度(?:来看|看|出发)", "tpl_angle"),
    (r"所谓[^。]{2,20}[，,]", "tpl_so_called"),
    (r"我们(?:可以|不妨|不妨先|需要)", "tpl_we_can"),
    (r"(?:必须|应当|应该)(?:明确|注意|把握|认识到)", "tpl_modal"),
    (r"这(?:不仅|不但)[^。]{2,40}(?:更|还|而且)", "tpl_notonly2"),
    (r"第一步|第二步|第三步|第四步|步骤[一二三四]", "tpl_steps"),
    (r"公式[一二三四五]|模板[一二三四五]|套路", "tpl_formula"),
    (r"举例[：:]|例如[：:]|比如[：:]|如[：:]", "tpl_example"),
    (r"总之|综上|由此可见|不难(?:发现|看出)", "tpl_conclusion"),
    (r"值得(?:注意|关注|一提)的是", "tpl_noteworthy"),
    (r"在很大(?:程度|意义上)", "tpl_degree"),
    (r"起到了[^。]{2,20}作用", "tpl_role"),
    (r"(?:具有|产生)(?:重要|深远|积极)(?:的)?(?:意义|影响|作用)", "tpl_significance"),
    (r"为[^。]{2,20}提供了[^。]{2,20}(?:基础|条件|保障|支撑)", "tpl_provide"),
    (r"是[^。]{2,20}的(?:重要|集中|典型)(?:体现|表现|缩影|产物)", "tpl_essence"),
    (r"本质上是", "tpl_essence2"),
    (r"所谓[^。]{2,16}就是", "tpl_define"),
    (r"不(?:是|仅)[^。]{2,20}而是", "tpl_contrast"),
    (r"从[^。]{2,12}到[^。]{2,12}[：:]", "tpl_from_to"),
    (r"(?:推动|促进|带动|重塑|催生)了[^。]{2,24}", "tpl_causal"),
    (r"最终[^。]{2,20}(?:结果|结局)", "tpl_final"),
]
TEMPLATE_RE = [(re.compile(p), c) for p, c in TEMPLATE_PATTERNS]

SPEC: Dict[str, float] = {
    "template_density": 1.30,
    "connective_density": 0.90,
    "enumerator_density": 0.85,
    "booster_density": 0.55,
    "hedge_density": 0.35,
    "sent_len_cv": -0.75,
    "burstiness": -0.90,
    "clause_len_cv": -0.45,
    "punct_entropy": -0.60,
    "mattr": -0.85,
    "hapax_ratio": -0.55,
    "bigram_entropy": -0.60,
    "self_overlap": 1.10,
    "skeleton_repeat": 0.95,
    "terminal_entropy": -0.50,
    "copula_density": 0.30,
    "formal_density": 0.55,
    "evidential_density": 0.45,
    "you_density": -0.95,
    "we_density": -0.75,
    "digit_density": -0.65,
    "date_density": -0.70,
    "quote_density": -0.35,
    "dash_density": -0.45,
    "ellipsis_density": -0.40,
    "question_density": -0.30,
    "colloquial_density": -0.55,
    "semicolon_density": -0.25,
    "paren_density": -0.25,
    "sentence_count": 0.0,
    "char_count": 0.0,
}

STRICT_SPEC: Dict[str, float] = {
    **SPEC,
    "you_density": -0.10,
    "we_density": -0.10,
    "colloquial_density": -0.05,
    "question_density": 0.10,
    "quote_density": 0.10,
    "template_density": 1.80,
    "enumerator_density": 1.20,
    "skeleton_repeat": 1.30,
    "self_overlap": 1.25,
}


def clean(text: str) -> str:
    return WS.sub("", text.replace("\r", "\n"))


def split_sentences(text: str) -> List[Tuple[int, int]]:
    spans: List[Tuple[int, int]] = []
    cursor = 0
    for m in SENT_END.finditer(text):
        end = m.end()
        piece = text[cursor:end]
        if CJK.search(piece) or LATIN_PIECE.search(piece):
            spans.append((cursor, end))
        cursor = end
    if cursor < len(text):
        tail = text[cursor:]
        if CJK.search(tail) or LATIN_PIECE.search(tail):
            spans.append((cursor, len(text)))
    out: List[Tuple[int, int]] = []
    for a, b in spans:
        while a < b and text[a] in "\n、,，":
            a += 1
        while b > a and text[b - 1] in "\n":
            b -= 1
        if b > a and (CJK.search(text[a:b]) or LATIN_PIECE.search(text[a:b])):
            out.append((a, b))
    return out


LATIN_PIECE = re.compile(r"[A-Za-z]{2,}")


def split_clauses(s: str) -> List[str]:
    return [c for c in re.split(r"[，、；：,;:]", s) if CJK.search(c)]


def bigrams(chars: Sequence[str]) -> List[str]:
    return [chars[i] + chars[i + 1] for i in range(len(chars) - 1)]


def entropy(counts: Dict[str, int]) -> float:
    total = sum(counts.values())
    if total <= 1:
        return 0.0
    e = 0.0
    for v in counts.values():
        p = v / total
        e -= p * math.log(p, 2)
    return e


def normalized_entropy(counts: Dict[str, int], cap: int = 0) -> float:
    e = entropy(counts)
    n = sum(counts.values())
    if n <= 1:
        return 0.0
    k = len(counts) if cap == 0 else min(len(counts), cap)
    return e / max(1e-9, math.log(max(2, k), 2))


def mattr(text: str, window: int = 60) -> float:
    chars = [c for c in text if CJK.match(c)]
    if len(chars) < window * 2:
        window = max(8, len(chars) // 2)
    grams = bigrams(chars)
    if len(grams) < window:
        return 0.5
    window_counts: Dict[str, int] = {}
    out: List[float] = []
    for i in range(len(grams)):
        if i >= window:
            old = grams[i - window]
            window_counts[old] -= 1
            if window_counts[old] <= 0:
                del window_counts[old]
        g = grams[i]
        window_counts[g] = window_counts.get(g, 0) + 1
        if i >= window - 1:
            out.append(len(window_counts) / window)
    return statistics.fmean(out[-64:]) if out else 0.5


def hapax_ratio(text: str) -> float:
    chars = [c for c in text if CJK.match(c)]
    grams = bigrams(chars)
    if not grams:
        return 0.0
    counts: Dict[str, int] = {}
    for g in grams:
        counts[g] = counts.get(g, 0) + 1
    return sum(1 for v in counts.values() if v == 1) / len(counts)


def count_terms(text: str, terms: Iterable[str]) -> int:
    return sum(text.count(t) for t in terms)


def template_hits(text: str) -> Tuple[int, Dict[str, int]]:
    codes: Dict[str, int] = {}
    total = 0
    for rx, code in TEMPLATE_RE:
        n = len(rx.findall(text))
        if n:
            codes[code] = codes.get(code, 0) + n
            total += n
    return total, codes


def self_overlap(sents: Sequence[str], gram: int = 3) -> float:
    sets: List[set] = []
    for s in sents:
        chars = [c for c in s if not c.isspace()]
        if len(chars) < gram:
            continue
        sets.append({("".join(chars[i:i + gram])) for i in range(len(chars) - gram + 1)})
    if len(sets) < 3:
        return 0.0
    vals: List[float] = []
    for i in range(len(sets)):
        for j in range(i + 3, len(sets)):
            a, b = sets[i], sets[j]
            u = len(a | b)
            if u:
                vals.append(len(a & b) / u)
    if not vals:
        return 0.0
    vals.sort(reverse=True)
    return statistics.fmean(vals[: max(3, min(12, len(vals)))])


def skeleton_ratio(sents: Sequence[str]) -> float:
    pats: Dict[str, int] = {}
    for s in sents:
        body = re.sub(r"[0-9A-Za-z]+", "#", s)
        body = re.sub(r"[“”‘’《》\"]", "", body)
        chars = [c for c in body if CJK.match(c) or c == "#"]
        if len(chars) < 6:
            continue
        key = "".join(chars[:6]) + "|" + "".join(chars[-4:])
        pats[key] = pats.get(key, 0) + 1
    if not pats:
        return 0.0
    rep = sum(v for v in pats.values() if v >= 2)
    return rep / len(sents)


def terminal_entropy(sents: Sequence[str]) -> float:
    counts: Dict[str, int] = {}
    for s in sents:
        body = re.sub(r"[。！？!?…；;，,\s]", "", s)
        if len(body) >= 2:
            key = body[-2:]
            counts[key] = counts.get(key, 0) + 1
    return normalized_entropy(counts)


def burstiness(sents: Sequence[str]) -> float:
    lens = [len(re.sub(r"\s", "", s)) for s in sents]
    if len(lens) < 3:
        return 0.0
    m = statistics.fmean(lens)
    sd = statistics.pstdev(lens)
    if m + sd <= 0:
        return 0.0
    return (sd - m) / (sd + m)


def cv(values: Sequence[float]) -> float:
    if len(values) < 2:
        return 0.0
    m = statistics.fmean(values)
    if m <= 0:
        return 0.0
    return statistics.pstdev(values) / m


PUNCT_CHARS = "，。、；：？！“”‘’（）《》——…·"


def punct_profile(text: str) -> Dict[str, float]:
    counts: Dict[str, int] = {}
    n = 0
    for c in text:
        if c in PUNCT_CHARS:
            counts[c] = counts.get(c, 0) + 1
            n += 1
    if not counts:
        return {"punct_entropy": 0.0, "quote_density": 0.0, "dash_density": 0.0,
                "ellipsis_density": 0.0, "semicolon_density": 0.0, "paren_density": 0.0}
    e = normalized_entropy(counts)
    return {
        "punct_entropy": e,
        "quote_density": counts.get("“", 0) / n,
        "dash_density": counts.get("—", 0) / n,
        "ellipsis_density": counts.get("…", 0) / n,
        "semicolon_density": (counts.get("；", 0) + counts.get(";", 0)) / n,
        "paren_density": (counts.get("（", 0) + counts.get("(", 0)) / n,
    }


def per_k(text: str, n_terms: int, k: int = 1000) -> float:
    cjk = len(CJK.findall(text))
    if cjk == 0:
        return 0.0
    return n_terms / cjk * k


def document_features(text: str, sents: Optional[Sequence[str]] = None) -> Dict[str, float]:
    if sents is None:
        spans = split_sentences(text)
        sents = [text[a:b] for a, b in spans]
    clean_text = clean(text)
    cjk_len = max(1, len(CJK.findall(clean_text)))
    hits, codes = template_hits(clean_text)
    cl = [len(re.sub(r"\s", "", s)) for s in sents]
    clauses = [split_clauses(s) for s in sents]
    clause_lens = [len(c) for row in clauses for c in row]
    chars = [c for c in clean_text if CJK.match(c)]
    bg_counts: Dict[str, int] = {}
    for g in bigrams(chars):
        bg_counts[g] = bg_counts.get(g, 0) + 1
    f: Dict[str, float] = {
        "char_count": float(cjk_len),
        "sentence_count": float(len(sents)),
        "template_density": hits / max(1.0, cjk_len / 100),
        "connective_density": per_k(clean_text, count_terms(clean_text, CONNECTIVES)),
        "enumerator_density": per_k(clean_text, len(ENUMERATORS.findall(clean_text))),
        "booster_density": per_k(clean_text, count_terms(clean_text, BOOSTERS)),
        "hedge_density": per_k(clean_text, count_terms(clean_text, HEDGES)),
        "sent_len_cv": cv(cl),
        "burstiness": burstiness(sents),
        "clause_len_cv": cv(clause_lens),
        "mattr": mattr(clean_text),
        "hapax_ratio": hapax_ratio(clean_text),
        "bigram_entropy": normalized_entropy(bg_counts),
        "self_overlap": self_overlap(sents),
        "skeleton_repeat": skeleton_ratio(sents),
        "terminal_entropy": terminal_entropy(sents),
        "copula_density": per_k(clean_text, clean_text.count("是") + clean_text.count("的")),
        "formal_density": per_k(clean_text, count_terms(clean_text, WRITTEN_FORMAL)),
        "evidential_density": per_k(clean_text, count_terms(clean_text, EVIDENTIAL)),
        "you_density": per_k(clean_text, clean_text.count("你")),
        "we_density": per_k(clean_text, clean_text.count("我们") + clean_text.count("咱们")),
        "digit_density": per_k(clean_text, len(re.findall(r"\d", clean_text))),
        "date_density": per_k(clean_text, len(re.findall(r"\d{2,4}\s*年", clean_text))),
        "question_density": per_k(clean_text, len(re.findall(r"[？?]", clean_text))),
        "colloquial_density": per_k(clean_text, count_terms(clean_text, COLLOQUIAL)),
    }
    f.update(punct_profile(clean_text))
    f["_template_codes"] = codes
    return f


@dataclass
class ReferenceStats:
    mean: Dict[str, float] = field(default_factory=dict)
    sd: Dict[str, float] = field(default_factory=dict)

    def z(self, name: str, value: float) -> float:
        m = self.mean.get(name, 0.0)
        s = self.sd.get(name, 1.0) or 1.0
        return max(-4.0, min(4.0, (value - m) / s))

    def to_json(self) -> Dict[str, Dict[str, float]]:
        return {"mean": self.mean, "sd": self.sd}

    @classmethod
    def from_json(cls, obj: Dict[str, Dict[str, float]]) -> "ReferenceStats":
        return cls(mean=obj.get("mean", {}), sd=obj.get("sd", {}))


def build_reference(paths: Sequence[Path], min_cjk: int = 800) -> ReferenceStats:
    rows: List[Dict[str, float]] = []
    for p in paths:
        try:
            raw = p.read_text(encoding="utf-8", errors="ignore")
        except Exception:
            continue
        raw = re.sub(r"```[\s\S]*?```", "", raw)
        raw = re.sub(r"^\s*[#>|\-*`]+", "", raw, flags=re.M)
        if len(CJK.findall(raw)) < min_cjk:
            continue
        f = document_features(raw)
        f.pop("_template_codes", None)
        rows.append(f)
    if not rows:
        return ReferenceStats()
    names = [k for k in rows[0] if not k.startswith("_")]
    mean = {k: statistics.fmean(r[k] for r in rows) for k in names}
    sd = {k: (statistics.pstdev(r[k] for r in rows) or 1.0) for k in names}
    return ReferenceStats(mean=mean, sd=sd)


def load_or_build_reference(cache: Path, corpus_dirs: Sequence[Path]) -> ReferenceStats:
    if cache.exists():
        try:
            return ReferenceStats.from_json(json.loads(cache.read_text(encoding="utf-8")))
        except Exception:
            pass
    files = sorted(p for d in corpus_dirs for p in d.rglob("*.md"))[:400]
    stats = build_reference(files)
    if stats.mean:
        cache.parent.mkdir(parents=True, exist_ok=True)
        cache.write_text(json.dumps(stats.to_json(), ensure_ascii=False), encoding="utf-8")
    return stats


def linear_score(f: Dict[str, float], stats: ReferenceStats, spec: Dict[str, float], scale: float = 0.30, bias: float = 0.0) -> Tuple[float, Dict[str, float]]:
    num = bias
    contrib: Dict[str, float] = {}
    denom = 0.0
    for name, w in spec.items():
        if w == 0.0 or name not in f:
            continue
        z = stats.z(name, float(f[name]))
        term = w * z
        contrib[name] = round(term, 4)
        num += term
        denom += abs(w) * abs(z)
    raw = num * scale
    return raw, contrib


def strictness_bucket(raw: float, temperature: float) -> float:
    return 1.0 / (1.0 + math.exp(-raw * temperature))
