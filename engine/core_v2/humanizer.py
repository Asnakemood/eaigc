"""改写模拟器（对抗增广用）：模拟商用 Humanizer 的常见手法，生成难负样本。"""
import random, re

SYN = {"此外": ["另外", "还有一点"], "因此": ["所以", "所以说"], "然而": ["不过", "可是"],
       "显著": ["明显", "挺明显"], "充分": ["足够", "够"], "进行": ["做", "搞"],
       "具有": ["有", "带着"], "探讨": ["聊", "说说"], "阐述": ["讲", "说清楚"],
       "构建": ["搭", "拼出"], "机制": ["门道", "路数"], "维度": ["角度", "层面"],
       "体系": ["整体", "一整套"], "彰显": ["显出", "看得出来"], "蕴含": ["藏着", "含着"],
       "蓬勃": ["旺", "火热"], "深厚": ["很深", "厚实"], "绵延": ["延续", "一直传下来"]}
FILL = ["说实话，", "其实，", "说白了，", "我举个例子，", "你可能会问，", "换句话说，", "简单讲，"]
TAIL = ["这一点挺关键。", "这事儿不复杂。", "大概就这样。", "你可以自己体会下。"]


def rewrite(t: str, seed: int = 0) -> str:
    r = random.Random(seed)
    for k, vs in SYN.items():
        if k in t:
            t = t.replace(k, r.choice(vs))
    sents = [s for s in re.split(r"(?<=[。！？])", t) if s.strip()]
    out = []
    for s in sents:
        if len(s) > 46 and r.random() < 0.7:
            cut = s.find("，", 18)
            if cut > 0:
                s = s[:cut] + "。" + r.choice(FILL) + s[cut + 1:]
        if len(s) > 60 and r.random() < 0.5:
            mid = len(s) // 2
            for p in ("，", "、", "的"):
                k = s.find(p, mid - 8)
                if k > 0:
                    s = s[:k] + "。" + s[k + 1:]
                    break
        if r.random() < 0.22:
            s = r.choice(FILL) + s
        if r.random() < 0.12 and not s.endswith("？"):
            s = s[:-1] + "。" + r.choice(TAIL) if s.endswith("。") else s
        out.append(s)
    t = "".join(out)
    t = t.replace("；", "。").replace("、", "和")
    return t
