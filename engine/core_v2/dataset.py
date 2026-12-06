from __future__ import annotations

import hashlib
import json
import random
import re
from collections import Counter, defaultdict
from pathlib import Path
from typing import Dict, Iterable, List, Tuple

from .features import CJK
from .train import chunk_answer

HC3 = Path("/tmp/hc3zh.jsonl")
EXTRA = Path("/tmp/corpus_add")
OUT_DIR = Path("/tmp/eaigc_dataset")
LASTDE_DIR = Path("/tmp/repos2/Lastde_Detector/datasets")
SEQX_DIR = Path("/tmp/repos2/SeqXGPT/SeqXGPT/dataset")
TARGET = 20000
MIN_CJK, MAX_CJK = 60, 520

DOMAIN_RULES: List[Tuple[str, str]] = [
    ("教育", "学生|教师|课程|考试|教材|课堂|复习|高考|论文|毕业论文|专业|学院|讲授|知识点|解题|作业"),
    ("医疗", "患者|治疗|疾病|药物|临床|症状|诊断|医生|用药|康复|感染|手术"),
    ("法律", "法律|法规|条款|法院|判决|合同|诉讼|权利|义务|司法|行政|侵权|赔偿"),
    ("财经", "GDP|经济|市场|投资|股票|基金|货币|通胀|利率|消费|贸易|企业|营收|财务"),
    ("技术", "代码|程序|接口|函数|框架|数据库|服务器|部署|性能|算法|配置|编译|版本|开源|API|BUG"),
    ("百科", "是指|定义|概念|历史|起源|发展于|属于|被称为|由.*组成|位于"),
    ("文艺", "诗|小说|散文|情感|爱情|回忆|夜色|月光|故乡|母亲|少年|天空"),
]


def norm(text: str) -> str:
    t = re.sub(r"[ \t\u3000\u00a0]+", "", text)
    t = re.sub(r"\n{2,}", "\n", t)
    return t.strip()


def cjk_len(t: str) -> int:
    return len(CJK.findall(t))


def domain_of(text: str, source: str) -> str:
    if source.startswith("hc3:medicine"):
        return "医疗"
    if source.startswith("hc3:finance"):
        return "财经"
    if source.startswith("hc3:law"):
        return "法律"
    if source.startswith("hc3:baike"):
        return "百科"
    if source.startswith("readme"):
        return "技术"
    if source.startswith("wiki"):
        return "百科"
    best, hits = "通用", 0
    for name, pattern in DOMAIN_RULES:
        n = len(re.findall(pattern, text))
        if n > hits:
            best, hits = name, n
    return best if hits >= 2 else "通用"


def sig(text: str, n: int = 6) -> str:
    grams = {text[i:i + n] for i in range(0, max(1, len(text) - n), 3)}
    h = sorted(grams)[:24]
    return hashlib.sha1("|".join(h).encode()).hexdigest()[:16]


def accept(text: str) -> bool:
    n = cjk_len(text)
    if n < MIN_CJK or n > MAX_CJK:
        return False
    if n / max(1, len(text)) < 0.62:
        return False
    if len(re.findall(r"[A-Za-z]{6,}", text)) > n / 8:
        return False
    return True


def chunk_text(text: str, rng: random.Random, take: int = 3) -> List[str]:
    return [norm(c) for c in chunk_answer(text, rng, take=take)]


def from_hc3(quotas: Dict[str, int], rng: random.Random) -> List[Dict[str, object]]:
    rows: List[Dict[str, object]] = []
    counts = defaultdict(int)
    with HC3.open(encoding="utf-8") as f:
        for line in f:
            try:
                d = json.loads(line)
            except Exception:
                continue
            src = d.get("source", "")
            for key, label, gen, qkey in (("human_answers", 0, "human", "human:"), ("chatgpt_answers", 1, "chatgpt", "ai:")):
                q = qkey + src
                if counts[q] >= quotas.get(q, 0):
                    continue
                for item in d.get(key) or []:
                    txt = item.get("text", "") if isinstance(item, dict) else str(item)
                    for c in chunk_text(txt, rng):
                        if counts[q] >= quotas.get(q, 0):
                            break
                        if not accept(c):
                            continue
                        rows.append({"text": c, "label": label, "generator": gen, "source": f"hc3:{src}", "lang": "zh"})
                        counts[q] += 1
    return rows


def from_file(path: Path, label: int, gen: str, source: str, quota: int, rng: random.Random) -> List[Dict[str, object]]:
    rows: List[Dict[str, object]] = []
    if not path.exists():
        return rows
    text = path.read_text(encoding="utf-8", errors="ignore")
    text = re.sub(r"```[\s\S]*?```", " ", text)
    text = re.sub(r"!\[[^\]]*\]\([^)]*\)", " ", text)
    docs = [d for d in re.split(r"\n\s*\n", text) if cjk_len(d) >= 80]
    for doc in docs:
        for c in chunk_text(doc, rng, take=2):
            if len(rows) >= quota:
                return rows
            if accept(c):
                rows.append({"text": c, "label": label, "generator": gen, "source": source, "lang": "zh"})
    return rows


def from_lastde(rng: random.Random, quota_h: int = 400, quota_a: int = 400) -> List[Dict[str, object]]:
    rows: List[Dict[str, object]] = []
    p = LASTDE_DIR / "multi_language_data" / "economy_chinese_qwen1.5_7b.raw_data.json"
    if not p.exists():
        return rows
    d = json.loads(p.read_text(encoding="utf-8"))
    for key, label, gen in (("original", 0, "human"), ("sampled", 1, "qwen1.5-7b")):
        got = 0
        for doc in d.get(key) or []:
            if got >= (quota_h if label == 0 else quota_a):
                break
            for c in chunk_text(str(doc), rng, take=2):
                if got >= (quota_h if label == 0 else quota_a):
                    break
                if accept(c):
                    rows.append({"text": c, "label": label, "generator": gen,
                                 "source": f"lastde:{'human' if label == 0 else 'qwen'}", "lang": "zh"})
                    got += 1
    return rows


def seqx_stress(n_per: int = 500) -> Dict[str, int]:
    files = {"human": "en_human_lines.jsonl", "gpt3": "en_gpt3_lines.jsonl"}
    counts = {}
    out_path = OUT_DIR / "en_stress.jsonl"
    with out_path.open("w", encoding="utf-8") as fo:
        for label, fn in files.items():
            p = SEQX_DIR / "SeqXGPT-Bench" / fn
            if not p.exists():
                counts[label] = 0
                continue
            n = 0
            with p.open(encoding="utf-8") as f:
                for line in f:
                    if n >= n_per:
                        break
                    d = json.loads(line)
                    t = re.sub(r"\s+", " ", str(d.get("text", ""))).strip()
                    if len(t) < 60:
                        continue
                    fo.write(json.dumps({"text": t, "label": 0 if label == "human" else 1,
                                         "source": f"seqxgpt:{label}"}, ensure_ascii=False) + "\n")
                    n += 1
            counts[label] = n
    return counts


def dedupe(rows: List[Dict[str, object]]) -> List[Dict[str, object]]:
    seen_hash, seen_sig = set(), set()
    out: List[Dict[str, object]] = []
    for r in rows:
        t = r["text"]
        h = hashlib.sha1(t.encode()).hexdigest()
        if h in seen_hash:
            continue
        s = sig(t)
        if s in seen_sig:
            continue
        seen_hash.add(h)
        seen_sig.add(s)
        out.append(r)
    return out


def build(target: int = 21000, seed: int = 20261128) -> Dict[str, object]:
    rng = random.Random(seed)
    human_q = {"human:baike": 2400, "human:open_qa": 1500, "human:nlpcc_dbqa": 1300,
               "human:psychology": 900, "human:medicine": 900, "human:finance": 600, "human:law": 400}
    ai_q = {"ai:baike": 3600, "ai:open_qa": 3000, "ai:nlpcc_dbqa": 1600,
            "ai:psychology": 1000, "ai:medicine": 1000, "ai:finance": 800, "ai:law": 600}

    rows: List[Dict[str, object]] = []
    rows += from_hc3({**human_q, **ai_q}, rng)
    rows += from_file(EXTRA / "wiki_zh.txt", 0, "human", "wiki:zh", 5600, rng)
    rows += from_file(EXTRA / "readmes.md", 0, "human", "readme:github", 200, rng)
    rows += from_lastde(rng, 400, 400)

    rows = dedupe(rows)
    hum = [r for r in rows if r["label"] == 0]
    ai = [r for r in rows if r["label"] == 1]
    rng.shuffle(hum)
    rng.shuffle(ai)
    half = target // 2
    hum, ai = hum[:half], ai[:half]
    final = hum + ai
    rng.shuffle(final)

    for i, r in enumerate(final, 1):
        r["id"] = f"E{i:06d}"
        r["domain"] = domain_of(r["text"], r["source"])
        r["chars"] = cjk_len(r["text"])

    OUT_DIR.mkdir(parents=True, exist_ok=True)
    with (OUT_DIR / "samples.jsonl").open("w", encoding="utf-8") as f:
        for r in final:
            f.write(json.dumps({"id": r["id"], "text": r["text"], "label": r["label"],
                                "generator": r["generator"], "source": r["source"],
                                "domain": r["domain"], "lang": "zh", "chars": r["chars"]}, ensure_ascii=False) + "\n")

    label_c = Counter("AI" if r["label"] == 1 else "HUMAN" for r in final)
    dom_c = Counter(r["domain"] for r in final)
    src_c = Counter(r["source"] for r in final)
    gen_c = Counter(r["generator"] for r in final)
    stats = {
        "target": target, "total": len(final),
        "label": dict(label_c), "domain": dict(dom_c.most_common()),
        "source": dict(src_c.most_common()), "generator": dict(gen_c),
        "avg_chars": round(sum(r["chars"] for r in final) / len(final), 1),
        "min_chars": min(r["chars"] for r in final), "max_chars": max(r["chars"] for r in final),
        "file": str(OUT_DIR / "samples.jsonl"),
    }
    stats["seqx_stress"] = seqx_stress()
    (OUT_DIR / "stats.json").write_text(json.dumps(stats, ensure_ascii=False, indent=1), encoding="utf-8")
    return stats


if __name__ == "__main__":
    s = build()
    print(json.dumps(s, ensure_ascii=False))
