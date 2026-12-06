"""规整度轴：衡量文体是否呈现机器偏好的高度整齐结构（对偶、排比、四字格、等长句、零口语）。"""
import re, math
from statistics import mean, pstdev

CLASSICAL = ("之其乃矣焉夫盖斯兹暨遂故而则皆亦咸悉俱凡但凡唯惟", "鸿蒙肇始薪火赓续绵延赓续砥砺革鼎积淀铸就彰显蕴涵滥觞圭臬渊薮圭璋磅礴浩瀚恢弘寥廓峥嵘蹉跎砥砺涵养浸润赓续")
CLASS_WORDS = ["鸿蒙","肇始","薪火","赓续","绵延","砥砺","积淀","铸就","彰显","蕴涵","滥觞","圭臬","渊薮","磅礴","浩瀚","恢弘","寥廓","峥嵘","涵养","浸润","气象","气度","内核","基因","根脉","滥觞","发端","承续","嬗变","勃兴","式微","圭角"]
HEDGES = ["可能","或许","大概","也许","似乎","估计","差不多","应该是","不一定","未必"]
COLLOQ = ["其实","真的","挺","特别","超级","反正","咋","啥","哈","啦","嘛","吧","呢","啊"]
PARALLEL_MARK = ["既","又","不仅","而且","一方面","另一方面","从","到","由","至"]

def _sents(t):
    return [s.strip() for s in re.split(r"[。！？；\n]", t) if len(s.strip()) >= 4]

def _clauses(s):
    return [c for c in re.split(r"[，、,]", s) if c.strip()]

def four_char_ratio(t):
    zh = re.findall(r"[\u4e00-\u9fa5]{4}", t)
    zh_all = re.findall(r"[\u4e00-\u9fa5]+", t)
    if not zh_all: return 0.0
    tot = sum(len(x) for x in zh_all)
    return min(1.0, 4 * len(zh) / max(tot, 1))

def parallel_pairs(t):
    ss = _sents(t); n = 0
    for i in range(len(ss) - 1):
        a, b = ss[i], ss[i + 1]
        if abs(len(a) - len(b)) <= 2 and len(a) >= 8:
            ca, cb = _clauses(a), _clauses(b)
            if len(ca) == len(cb) and len(ca) >= 2:
                same = sum(1 for x, y in zip(ca, cb) if abs(len(x) - len(y)) <= 2)
                if same >= len(ca) - 1:
                    n += 1
    return n

def anaphora_series(t):
    ss = _sents(t); n, run = 0, 1
    for i in range(1, len(ss)):
        a, b = ss[i - 1], ss[i]
        if a[:2] == b[:2] and len(a) > 6 and len(b) > 6:
            run += 1
            if run == 3: n += 1
        else:
            run = 1
    return n

def classical_density(t):
    hits = sum(t.count(w) for w in CLASS_WORDS)
    hits += len([c for c in t if c in "之乎者也矣焉哉"])
    return hits / max(len(t), 1) * 100

def uniform_len(t):
    ss = _sents(t)
    if len(ss) < 3: return 0.0, 0.0
    L = [len(s) for s in ss]
    cv = pstdev(L) / max(mean(L), 1)
    return cv, mean(L)

def zero_colloquial(t):
    return sum(t.count(w) for w in HEDGES + COLLOQ) / max(len(_sents(t)), 1)

def comma_cadence(t):
    cl = [len(c) for c in re.split(r"[，、]", t) if c.strip()]
    if len(cl) < 4: return 0.0
    return 1.0 - min(1.0, pstdev(cl) / max(mean(cl), 1))

def regularity(t):
    fc = four_char_ratio(t)
    pp = parallel_pairs(t)
    an = anaphora_series(t)
    cd = classical_density(t)
    cv, ml = uniform_len(t)
    zc = zero_colloquial(t)
    cc = comma_cadence(t)
    sents = max(len(_sents(t)), 1)
    raw = {
        "four_char": fc,
        "parallel": pp / sents,
        "anaphora": an / sents,
        "classical": min(1.0, cd / 3.0),
        "len_cv": max(0.0, 1.0 - cv / 0.6),
        "no_hedge": max(0.0, 1.0 - zc / 2.0),
        "cadence": cc,
    }
    w = {"four_char": 0.22, "parallel": 0.20, "anaphora": 0.14, "classical": 0.16, "len_cv": 0.14, "no_hedge": 0.06, "cadence": 0.08}
    score = sum(raw[k] * w[k] for k in raw)
    return {"score": round(min(1.0, max(0.0, score)), 4), "parts": {k: round(v, 4) for k, v in raw.items()},
            "counts": {"parallel_pairs": pp, "anaphora": an, "avg_sent_len": round(ml, 1)}}
