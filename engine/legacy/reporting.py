from __future__ import annotations

import html
import io
from datetime import datetime
from typing import Any, Dict, List

LABELS = {
    "H": ("人工写作", "#146c2e", "#c4eed0"),
    "A": ("疑似 AI 生成", "#b3261e", "#fce8e6"),
    "P": ("疑似 AI 润色", "#8a5100", "#ffe0a8"),
    "M": ("混合", "#8a5100", "#ffe0a8"),
    "U": ("证据不足", "#41464c", "#eef2f8"),
    "T": ("机器翻译", "#6750a4", "#eaddff"),
}


def _esc(value: Any) -> str:
    return html.escape(str(value or ""))


def _pct(value: Any) -> str:
    try:
        return f"{float(value) * 100:.1f}%"
    except (TypeError, ValueError):
        return "—"


def _doc_header(result: Dict[str, Any]) -> str:
    doc = result.get("document", {})
    label = doc.get("label", "U")
    name, color, bg = LABELS.get(label, LABELS["U"])
    return f"""
    <div class="hero">
      <div>
        <div class="eyebrow">E-AIGC · 内容来源检测报告</div>
        <h1>{_esc(result.get('title') or '未命名文档')}</h1>
        <div class="meta">字符数 {doc.get('char_count', 0)} · 语言 {_esc(result.get('language', {}).get('primary', 'mixed'))} · 模型 {_esc(result.get('model_version', ''))}</div>
      </div>
      <div class="scorebox" style="border-color:{color};background:{bg}">
        <div class="score">{doc.get('score', 0):.1f}</div>
        <div class="score-label" style="color:{color}">{name}</div>
      </div>
    </div>
    """


def _summary(result: Dict[str, Any]) -> str:
    doc = result.get("document", {})
    signals = result.get("signals", {})
    rows = [
        ("AI 参与度", f"{doc.get('score', 0):.1f} / 100"),
        ("文档标签", LABELS.get(doc.get("label", "U"), LABELS["U"])[0]),
        ("置信度", f"{doc.get('confidence', 0):.3f}"),
        ("疑似 AI 字符占比", _pct(doc.get("ai_char_ratio", 0))),
        ("已排除字符", str(doc.get("excluded_chars", 0))),
        ("检测模式", str(result.get("engine", {}).get("mode", "fast"))),
    ]
    signal_rows = [
        ("S1 监督分类器", signals.get("s1_classifier")),
        ("S2 曲率代理", signals.get("s2_curvature")),
        ("S3 双模型对比", signals.get("s3_binoculars")),
        ("S4 风格计量", signals.get("s4_stylometry")),
        ("S5 AI 润色", signals.get("s5_polish")),
        ("S6 元数据", signals.get("s6_metadata")),
    ]
    def fmt(v: Any) -> str:
        return "未执行" if v is None else f"{float(v):.4f}"
    table = "".join(f"<tr><th>{_esc(k)}</th><td>{_esc(v)}</td></tr>" for k, v in rows)
    st = "".join(f"<tr><th>{_esc(k)}</th><td>{_esc(fmt(v))}</td></tr>" for k, v in signal_rows)
    return f"""
    <section class="card">
      <h2>结论摘要</h2>
      <div class="grid2">
        <table class="kv">{table}</table>
        <table class="kv">{st}</table>
      </div>
      <p class="muted">AI 概率是校准后的 0–1 数值，与标签、置信度分别表达“有多像”“是什么”“模型有多确定”。</p>
    </section>
    """


def _annotated(result: Dict[str, Any]) -> str:
    segments = result.get("segments", [])
    by_para: Dict[int, List[Dict[str, Any]]] = {}
    for seg in segments:
        by_para.setdefault(int(seg.get("paragraph_index", 1)), []).append(seg)
    blocks: List[str] = []
    for pidx, segs in sorted(by_para.items()):
        active = [s for s in segs if not s.get("excluded")]
        probs = [float(s.get("ai_probability", 0)) for s in active if s.get("text")]
        lengths = [max(1, len(s.get("text", ""))) for s in active]
        para_p = sum(p * l for p, l in zip(probs, lengths)) / max(1, sum(lengths)) if probs else 0
        parts: List[str] = []
        for seg in segs:
            label = seg.get("label", "U")
            name, color, bg = LABELS.get(label, LABELS["U"])
            prob = _pct(seg.get("ai_probability", 0))
            parts.append(
                f'<span class="seg" style="background:{bg};border-color:{color}">'
                f'{_esc(seg.get("text", ""))}'
                f'<span class="tag" style="color:{color}">{name} · AI {prob}</span>'
                f'</span>'
            )
        blocks.append(
            f'<div class="para"><div class="para-head">第 {pidx} 段 · 段 AI 概率 {para_p * 100:.1f}%</div>'
            f'{"".join(parts)}</div>'
        )
    return f"""
    <section class="card">
      <h2>逐段标注</h2>
      <div class="legend"><span style="background:#fce8e6;color:#b3261e">疑似 AI 生成</span><span style="background:#ffe0a8;color:#8a5100">AI 润色 / 混合</span><span style="background:#c4eed0;color:#146c2e">人工写作</span><span style="background:#eef2f8;color:#41464c">证据不足</span></div>
      {''.join(blocks)}
    </section>
    """


def _evidence(result: Dict[str, Any]) -> str:
    rows = []
    for seg in result.get("segments", []):
        if not seg.get("evidence"):
            continue
        label = seg.get("label", "U")
        name, color, _ = LABELS.get(label, LABELS["U"])
        rows.append(
            f"<tr><td>{seg.get('seq')}</td><td>{_esc(seg.get('text', '')[:80])}</td>"
            f"<td style=\"color:{color}\">{name}</td><td>{_pct(seg.get('ai_probability', 0))}</td>"
            f"<td>{_esc(' / '.join(seg.get('evidence', [])))}</td></tr>"
        )
    if not rows:
        return ""
    return f"""
    <section class="card">
      <h2>证据索引</h2>
      <table class="evidence"><thead><tr><th>#</th><th>文段</th><th>标签</th><th>AI 概率</th><th>证据码</th></tr></thead>
      <tbody>{''.join(rows)}</tbody></table>
    </section>
    """


def build_report_html(result: Dict[str, Any], title: str = "E-AIGC 检测报告") -> str:
    now = datetime.now().strftime("%Y-%m-%d %H:%M")
    return f"""<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8">
<title>{_esc(title)}</title>
<style>
@page {{ size: A4; margin: 16mm 14mm 18mm; @bottom-center {{ content: "E-AIGC · 第 " counter(page) " 页"; font-size: 8pt; color:#747a80; }} }}
* {{ box-sizing:border-box; }}
body {{ font-family:"Noto Sans CJK SC","Noto Sans SC","Microsoft YaHei",sans-serif; color:#1f1f1f; font-size:10pt; line-height:1.7; }}
h1,h2 {{ margin:0; font-weight:600; }}
h1 {{ font-size:22pt; }}
h2 {{ font-size:13pt; margin-bottom:3mm; padding-left:3mm; border-left:3pt solid #b3261e; }}
.hero {{ display:flex; justify-content:space-between; gap:8mm; border-bottom:2pt solid #0b57d0; padding-bottom:7mm; margin-bottom:7mm; }}
.eyebrow {{ color:#0b57d0; font-size:9pt; letter-spacing:.04em; margin-bottom:2mm; }}
.meta {{ color:#747a80; font-size:8.5pt; margin-top:2mm; }}
.scorebox {{ width:34mm; text-align:center; border:1pt solid; border-radius:4mm; padding:4mm 2mm; }}
.score {{ font-size:24pt; font-weight:700; line-height:1.1; }}
.score-label {{ font-size:9pt; margin-top:1mm; }}
.card {{ border:1pt solid #dfe3e8; border-radius:3mm; padding:5mm; margin-bottom:6mm; page-break-inside:avoid; }}
.grid2 {{ display:grid; grid-template-columns:1fr 1fr; gap:5mm; }}
.kv {{ width:100%; border-collapse:collapse; font-size:9pt; }}
.kv th {{ text-align:left; color:#747a80; font-weight:400; width:38%; padding:1.2mm 0; border-bottom:.3pt solid #eef2f8; }}
.kv td {{ padding:1.2mm 0; border-bottom:.3pt solid #eef2f8; }}
.muted {{ color:#747a80; font-size:8.5pt; margin:3mm 0 0; }}
.legend {{ display:flex; gap:2mm; margin-bottom:4mm; flex-wrap:wrap; }}
.legend span {{ font-size:8pt; border-radius:999px; padding:1mm 2.2mm; }}
.para {{ margin-bottom:4mm; page-break-inside:auto; }}
.para-head {{ font-size:8pt; color:#747a80; margin-bottom:1.2mm; }}
.seg {{ display:inline; padding:.4mm 1mm; border-bottom:1pt solid; border-radius:1mm; }}
.tag {{ display:inline-block; margin-left:1.2mm; font-size:7pt; font-weight:600; white-space:nowrap; }}
.evidence {{ width:100%; border-collapse:collapse; font-size:8pt; }}
.evidence th {{ background:#f0f4f9; padding:2mm; text-align:left; }}
.evidence td {{ padding:1.6mm 2mm; border-bottom:.3pt solid #dfe3e8; }}
.notice {{ background:#f0f4f9; border-radius:3mm; padding:4mm; color:#444746; font-size:8.5pt; }}
.footer {{ margin-top:8mm; color:#747a80; font-size:8pt; text-align:center; }}
</style></head><body>
{_doc_header(result)}
{_summary(result)}
{_annotated(result)}
{_evidence(result)}
<div class="notice"><strong>说明：</strong>本报告由 E-AIGC 基于统计与模型方法生成，仅作为内容来源的技术辅助判断，不构成学术不端、侵权、作者身份或法律责任的最终认定。AI 概率为校准后的模型输出，受文本长度、文体、语言与改写程度影响，存在误判可能。</div>
<div class="footer">E-AIGC · 崇阳恒东洋教育科技有限公司 / 陕西极码云教育科技工作室人工智能实验室 · help@exmc.cn · {now}</div>
</body></html>"""


def build_pdf(result: Dict[str, Any], title: str = "E-AIGC 检测报告") -> bytes:
    from weasyprint import HTML

    return HTML(string=build_report_html(result, title)).write_pdf()


def build_docx(result: Dict[str, Any], title: str = "E-AIGC 检测报告") -> bytes:
    from docx import Document
    from docx.enum.text import WD_COLOR_INDEX
    from docx.shared import Pt, RGBColor

    doc = Document()
    doc.styles["Normal"].font.name = "Noto Sans CJK SC"
    doc.styles["Normal"].font.size = Pt(10)
    doc.add_heading("E-AIGC 检测报告", level=0)
    doc.add_paragraph(title)
    d = result.get("document", {})
    doc.add_paragraph(
        f"AI 参与度：{d.get('score', 0):.1f}/100　标签：{LABELS.get(d.get('label', 'U'), LABELS['U'])[0]}　"
        f"置信度：{d.get('confidence', 0):.3f}　模式：{result.get('engine', {}).get('mode', 'fast')}"
    )

    by_para: Dict[int, List[Dict[str, Any]]] = {}
    for seg in result.get("segments", []):
        by_para.setdefault(int(seg.get("paragraph_index", 1)), []).append(seg)

    for pidx, segs in sorted(by_para.items()):
        active = [s for s in segs if not s.get("excluded")]
        probs = [float(s.get("ai_probability", 0)) for s in active if s.get("text")]
        lengths = [max(1, len(s.get("text", ""))) for s in active]
        para_p = sum(p * l for p, l in zip(probs, lengths)) / max(1, sum(lengths)) if probs else 0
        doc.add_heading(f"第 {pidx} 段 · 段 AI 概率 {para_p * 100:.1f}%", level=2)
        for seg in segs:
            label = seg.get("label", "U")
            name, color_hex, _ = LABELS.get(label, LABELS["U"])
            paragraph = doc.add_paragraph()
            run = paragraph.add_run(str(seg.get("text", "")))
            run.font.highlight_color = {
                "A": WD_COLOR_INDEX.RED,
                "P": WD_COLOR_INDEX.YELLOW,
                "M": WD_COLOR_INDEX.YELLOW,
                "H": WD_COLOR_INDEX.BRIGHT_GREEN,
                "U": WD_COLOR_INDEX.GRAY_25,
                "T": WD_COLOR_INDEX.TURQUOISE,
            }.get(label, WD_COLOR_INDEX.GRAY_25)
            note = paragraph.add_run(f"　[{name} · AI {_pct(seg.get('ai_probability', 0))}]")
            note.font.size = Pt(8)
            note.font.color.rgb = RGBColor.from_string(color_hex.lstrip("#"))
            evidence = " / ".join(seg.get("evidence", [])) or "无"
            doc.add_comment(
                run,
                text=f"AI 概率 {_pct(seg.get('ai_probability', 0))} · {name} · 证据 {evidence}",
                author="E-AIGC",
                initials="EA",
            )

    doc.add_heading("方法与局限", level=1)
    doc.add_paragraph(
        "本报告由 E-AIGC 生成，仅作为内容来源的技术辅助判断，不构成学术不端、侵权、作者身份或法律责任的最终认定。"
        "AI 概率为校准后的模型输出，受文本长度、文体、语言与改写程度影响，存在误判可能。"
    )
    buffer = io.BytesIO()
    doc.save(buffer)
    return buffer.getvalue()
