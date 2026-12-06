"""coreV2 检测报告（v2 模板）渲染：报告 JSON + 原文 → Jinja2 → Chromium PDF → AES-256 加密。

版式来源：/coreV2检测报告模板（三页 A4，第 1 页结论与分布图，第 2 页起逐句标注）。
分数口径：疑似度 70/60/50 分四色标尺；判定档位用发动机 policy 的长度分档参考线。
"""
from __future__ import annotations

import hashlib
import os
import re
from datetime import datetime
from pathlib import Path
from typing import Any, Dict, List, Optional

HERE = Path(__file__).resolve().parent
TPL_DIR = HERE / "report_tpl"

BRAND = {
    "name": "E-AIGC",
    "mark": "EA",
    "site": "eaigc.exmc.cn",
    "verify_url": "https://eaigc.exmc.cn/console.php?p=verify",
    "lab": "陕西极码云教育科技工作室人工智能实验室",
    "company": "崇阳恒东洋教育科技有限公司",
    "icp": "鄂ICP备2026018240号-1",
    "email": "help@exmc.cn",
}

# 部署方可覆盖品牌信息；默认保留作者与官方实例署名（MIT 与 Apache-2.0 均要求保留版权声明）
for _key, _env in (("site", "EAIGC_SITE"), ("verify_url", "EAIGC_VERIFY_URL"),
                   ("lab", "EAIGC_LAB"), ("company", "EAIGC_COMPANY"),
                   ("email", "EAIGC_EMAIL"), ("icp", "EAIGC_ICP")):
    if os.environ.get(_env):
        BRAND[_key] = os.environ[_env]

BAND_LABEL = {
    "0-100": "100 字以内",
    "100-300": "100 – 300 字",
    "300-800": "300 – 800 字",
    "800-inf": "800 字以上",
}
VERDICT_CN = {"ai": "像 AI", "uncertain": "说不准，需要人看", "human": "像人写"}
HEAD_RE = re.compile(r"^[一二三四五六七八九十]、|^第[一二三四五六七八九十]+[章节篇部分]|^参考文献|^References", re.I)

HEADER_TPL = """
<div style="width:100%; padding:0 24mm; box-sizing:border-box;
            font-family:'Noto Serif CJK SC',serif; color:#1a1a1a;">
  <div style="text-align:right; font-size:7.5pt; color:#555; margin-bottom:2.2mm;
              letter-spacing:.3pt;">AIGC 检测（<span class="pageNumber"></span>/<span class="totalPages"></span>）</div>
  <div style="display:flex; justify-content:space-between; align-items:flex-end;
              border-bottom:.6pt solid #8c8c8c; padding-bottom:1.8mm; font-size:8.6pt;">
    <div style="display:flex; align-items:center;">
      <svg viewBox="0 0 40 40" width="10.5" height="10.5" style="margin-right:1.4mm;">
        <path d="M13.5 11 5.5 20l8 9" fill="none" stroke="#0b57d0" stroke-width="3.4" stroke-linecap="round"/>
        <path d="M26.5 11l8 9-8 9" fill="none" stroke="#0b57d0" stroke-width="3.4" stroke-linecap="round"/>
        <circle cx="20" cy="20" r="2.6" fill="#0b57d0"/>
      </svg>
      <span style="letter-spacing:.6pt;">__BRAND__</span>
    </div>
    <div style="color:#333; letter-spacing:.2pt;">ID:__ID__</div>
    <div style="color:#333;">__SITE__</div>
  </div>
</div>
"""


def _norm(s: str) -> str:
    return re.sub(r"\s+", "", s or "")


def _level(p: Optional[float]) -> str:
    if p is None:
        return "gray"
    if p >= 70:
        return "high"
    if p >= 60:
        return "mid"
    if p >= 50:
        return "light"
    return "black"


def _coalesce(body: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
    """相邻同档位分句合并，避免角标挤占版面。"""
    out = []
    for item in body:
        if item["kind"] != "para":
            out.append(item)
            continue
        runs, cur = [], None
        for r in item["runs"]:
            same = cur is not None and cur["level"] == r["level"] and cur["level"] != "gray"
            if same:
                cur["text"] += r["text"]
                cur["_n"] += len(_norm(r["text"]))
                if r["score"] is not None:
                    cur["_w"] += r["score"] * len(_norm(r["text"]))
            else:
                if cur:
                    runs.append(cur)
                n = len(_norm(r["text"]))
                cur = {"text": r["text"], "score": r["score"], "level": r["level"], "_w": (r["score"] or 0) * n, "_n": n}
        if cur:
            runs.append(cur)
        for r in runs:
            if r["score"] is not None and r["_n"]:
                r["score"] = round(r["_w"] / r["_n"], 1)
            r.pop("_w", None)
            r.pop("_n", None)
        out.append({"kind": "para", "runs": runs})
    return out


def build_data(report: Dict[str, Any], text: str, title: str, author: str,
               task_code: str, submitted_at: str = "") -> Dict[str, Any]:
    doc = report.get("document") or {}
    policy = doc.get("policy") or {}
    ref_line = float(policy.get("threshold", 46.0) or 46.0)
    band = str(policy.get("band") or "800-inf")
    sents = report.get("sentences") or []

    paras = [p.strip() for p in (text or "").replace("\r\n", "\n").split("\n") if p.strip()]
    if not paras:
        paras = [title or "（无正文）"]

    # 段落字符区间（去空白归一）
    spans, off = [], 0
    for p in paras:
        n = len(_norm(p))
        spans.append((off, off + n))
        off += n

    # 句子 → 段落归位（按顺序定位，容忍句内空白差异）
    groups: List[List[Dict[str, Any]]] = [[] for _ in paras]
    full = "".join(paras)
    cursor = 0
    norm_full = _norm(full)
    # 建立归一坐标 → 原文段落索引映射
    def para_of(pos: int) -> int:
        for i, (a, b) in enumerate(spans):
            if a <= pos < max(b, a + 1):
                return i
        return len(paras) - 1

    norm_off = 0
    for s in sents:
        t = _norm(str(s.get("text") or ""))
        if not t:
            continue
        idx = norm_full.find(t, norm_off)
        if idx < 0:
            idx = norm_off
        mid = idx + len(t) / 2
        groups[para_of(int(mid))].append(s)
        norm_off = idx + len(t)

    body: List[Dict[str, Any]] = []
    stat = {"high": 0, "mid": 0, "light": 0, "black": 0, "gray": 0}
    total_chars = 0
    score_sum = 0.0
    judged_chars = 0

    for i, (p, g) in enumerate(zip(paras, groups)):
        if i == 0:
            kind = "title"
        elif HEAD_RE.match(p) and len(_norm(p)) <= 40:
            kind = "head"
        elif "内容由AI生成" in _norm(p) or "内容由 AI 生成" in p:
            kind = "note"
        else:
            kind = "para"
        n = len(_norm(p))
        total_chars += n
        if kind != "para" or not g:
            body.append({"kind": kind, "runs": [{"text": p, "score": None, "level": "gray"}]})
            stat["gray"] += n
            continue
        runs = []
        for s in g:
            sc = float(s.get("p") or 0.0)
            sn = len(_norm(str(s.get("text") or "")))
            runs.append({"text": str(s.get("text") or ""), "score": round(sc, 1), "level": _level(sc)})
            stat[runs[-1]["level"]] += sn
            score_sum += sc * sn
            judged_chars += sn
        body.append({"kind": "para", "runs": runs})

    body = _coalesce(body)

    # 片段：按约 200 字切分（小标题处强制断段），与「按 200 token 一段」口径一致
    seg_list: List[Dict[str, Any]] = []
    w = c = 0
    for item in body:
        for r in item["runs"]:
            n = len(_norm(r["text"]))
            if r["score"] is not None:
                w += r["score"] * n
                c += n
            if c >= 200:
                seg_list.append({"i": len(seg_list) + 1, "score": round(w / c, 1), "level": _level(w / c), "chars": c})
                w = c = 0
        if item["kind"] == "head" and c:
            seg_list.append({"i": len(seg_list) + 1, "score": round(w / c, 1), "level": _level(w / c), "chars": c})
            w = c = 0
    if c:
        seg_list.append({"i": len(seg_list) + 1, "score": round(w / c, 1), "level": _level(w / c), "chars": c})
    if not seg_list:
        sc0 = round(float(doc.get("score") or 0), 1)
        seg_list = [{"i": 1, "score": sc0, "level": _level(sc0), "chars": total_chars}]

    pct = lambda k: round(stat[k] / total_chars * 100, 2) if total_chars else 0.0
    score = round(float(doc.get("score") or 0), 1)
    weighted = round(score_sum / judged_chars, 1) if judged_chars else 0.0
    verdict = VERDICT_CN.get(str(doc.get("verdict") or "human"), "像人写")
    delta = round(score - ref_line, 1)
    tail = f"高出本档参考线 {delta} 分" if delta >= 0 else f"低于本档参考线 {abs(delta)} 分"

    rid = "EA-" + (submitted_at[:10].replace("-", "") if submitted_at else datetime.now().strftime("%Y%m%d")) \
          + "-" + hashlib.sha1((task_code or title or "EA").encode("utf-8")).hexdigest()[:6].upper()

    return {
        "brand": BRAND,
        "doc": {
            "report_id": rid,
            "title": title or paras[0],
            "author": author or "未署名",
            "submitted_at": submitted_at or datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
            "version": f"coreV2 v2.0（{report.get('engine') or 'core-1.4'}）",
            "lang": "中英双语",
            "words": total_chars,
            "paragraphs": len(body),
            "sentences": sum(len(it["runs"]) for it in body),
            "segments": len(seg_list),
            "length_band": BAND_LABEL.get(band, band),
            "ref_line": int(round(ref_line)),
            "verdict": verdict,
            "verdict_note": tail,
            "exports": "PDF",
        },
        "scores": {
            "overall": score,
            "weighted": weighted,
            "high_pct": pct("high"),
            "mid_pct": pct("mid"),
            "light_pct": pct("light"),
            "skipped_pct": pct("gray"),
        },
        "segments": seg_list,
        "body": body,
        "engine": {
            "model": f"coreV2 v2.0 · 中英双语（{report.get('engine') or 'eaigc-core-1.4'}，balanced 档）",
            "window": "按句切分并与段落对齐，片段按小标题归并",
            "thresholds": "长度分档：100 字内 88 · 100–300 字 84 · 300–800 字 70 · 800 字以上 46",
            "basis": "三轴推理：语义分类器 · 结构规整度 · Qwen2.5 困惑度；另叠加文体特征与句级扫描",
            "fallback": "不足 300 字只作提示、不下档位；标题与小标题不参与判定",
            "confidence": float(doc.get("confidence") or 0.0),
        },
        "notice": "输出为疑似度，不是判决书：分数高出参考线一大截判为「像 AI」，在参考线附近判为「说不准，需要人看」，明显低于参考线判为「像人写」。处分、退稿、评级等决定须由人看过原文后作出；认为结果有误可在工单中申请复核。",
    }


def render_html(data: Dict[str, Any], out_html: Path) -> Path:
    from jinja2 import Environment, FileSystemLoader
    env = Environment(loader=FileSystemLoader(str(TPL_DIR)), autoescape=False)
    html = env.get_template("template.html").render(**data)
    out_html.write_text(html, encoding="utf-8")
    return out_html


def render_pdf(html_path: Path, pdf_path: Path, data: Dict[str, Any]) -> Path:
    from playwright.sync_api import sync_playwright
    header = (HEADER_TPL.replace("__BRAND__", data["brand"]["name"])
              .replace("__ID__", data["doc"]["report_id"])
              .replace("__SITE__", data["brand"]["site"]))
    with sync_playwright() as p:
        browser = p.chromium.launch(args=["--no-sandbox", "--font-render-hinting=none", "--disable-dev-shm-usage"])
        page = browser.new_page()
        page.goto(html_path.resolve().as_uri(), wait_until="load")
        page.emulate_media(media="print")
        page.pdf(path=str(pdf_path), prefer_css_page_size=True, print_background=True,
                 display_header_footer=True, header_template=header, footer_template="<div></div>")
        browser.close()
    return pdf_path


def build_pdf(report: Dict[str, Any], text: str, title: str, author: str,
              task_code: str, submitted_at: str, password: str, workdir: Path) -> bytes:
    data = build_data(report, text, title, author, task_code, submitted_at)
    token = hashlib.sha256((task_code + submitted_at + str(data["scores"]["overall"])).encode()).hexdigest()[:12]
    html = render_html(data, workdir / f".report_{token}.html")
    pdf = render_pdf(html, workdir / f".report_{token}.pdf", data)
    raw = pdf.read_bytes()
    try:
        html.unlink()
        pdf.unlink()
    except OSError:
        pass
    if password:
        from report_builder import encrypt_pdf
        raw = encrypt_pdf(raw, password)
    return raw
