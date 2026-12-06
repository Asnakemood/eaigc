"""E-AIGC PDF 检测报告：HTML → WeasyPrint →  pikepdf 加密（免密查看 / 修改需密码）。"""
from __future__ import annotations

import datetime as _dt
import io
import html
from typing import Any, Dict, List

def _e(v: Any) -> str:
    return html.escape("" if v is None else str(v))


def _band_color(p: float) -> str:
    if p >= 62:
        return "#b3261e"
    if p >= 42:
        return "#a15c00"
    return "#1e6b34"


def _verdict(doc: Dict[str, Any]) -> tuple[str, str, str]:
    score = float(doc.get("score") or 0)
    label = str(doc.get("label") or "")
    if score >= 88:
        return "高度疑似 AI 生成", "#b3261e", "#fdecea"
    if score >= 70:
        return "疑似 AI 生成", "#a15c00", "#fef4e6"
    if score >= 46:
        return "不确定，建议人工复核", "#5f5f5f", "#f1f3f4"
    return "倾向人工写作", "#1e6b34", "#e8f5ec"


def _bars(dist: Dict[str, Any]) -> str:
    buckets: List[Dict[str, Any]] = dist.get("buckets") or []
    top = max([int(b.get("count") or 0) for b in buckets] + [1])
    rows = []
    for b in buckets:
        count = int(b.get("count") or 0)
        lo = int(str(b.get("range", "0-10")).split("-")[0]) if b.get("range") else 0
        color = "#b3261e" if lo >= 70 else ("#8a5100" if lo >= 40 else "#0b57d0")
        w = max(0.4, 100.0 * count / top) if count else 0
        rows.append(
            f'<tr><td class="brange">{_e(str(b.get("range", "")))}%</td>'
            f'<td class="btrack"><table class="btrack-in"><tr>'
            f'<td class="bfill" style="width:{w:.1f}%;background:{color}"></td>'
            f'<td class="bempty"></td></tr></table></td>'
            f'<td class="bnum">{count}</td></tr>'
        )
    return '<table class="bars">' + "".join(rows) + "</table>"


def build_report_html(report: Dict[str, Any], title: str, author: str, task_code: str) -> str:
    doc = report.get("document") or {}
    dist = report.get("distribution") or {}
    stats = report.get("text_stats") or {}
    sents = report.get("sentences") or []
    segs = report.get("segments") or []
    score = float(doc.get("score") or 0)
    text, color, bg = _verdict(doc)
    ts = report.get("analyzed_at") or _dt.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    axis_a = doc.get("axis_a")
    axis_b = doc.get("axis_b_learned") if doc.get("axis_b_learned") is not None else doc.get("axis_b")
    axis_p = doc.get("axis_ppl")

    def fmt(v: Any, suffix: str = "") -> str:
        return "—" if v is None else f"{float(v):.1f}{suffix}"

    rows = []
    for s in sents[:400]:
        p = float(s.get("p") or 0)
        rows.append(
            f'<tr><td class="seq">{_e(s.get("seq"))}</td>'
            f'<td class="ptxt" style="border-left:4px solid {_band_color(p)}">{_e(s.get("text"))}</td>'
            f'<td class="pp" style="color:{_band_color(p)}">{p:.1f}%</td></tr>'
        )
    if not rows:
        rows.append('<tr><td colspan="3" class="muted">引擎未返回句级明细（文档过短或句级模型未启用）。</td></tr>')

    seg_rows = []
    for g in segs[:60]:
        rate = g.get("rate")
        rate_txt = "—" if rate is None else f"{float(rate):.1f}%"
        seg_rows.append(
            f'<tr><td class="segname">{_e(g.get("name"))}</td>'
            f'<td class="pp">{rate_txt}</td>'
            f'<td class="ptxt">{_e(str(g.get("text") or "")[:160])}</td></tr>'
        )
    if not seg_rows:
        seg_rows.append('<tr><td colspan="3" class="muted">无分段明细</td></tr>')

    return f"""<!DOCTYPE html>
<html lang="zh-CN"><head><meta charset="utf-8"><title>{_e(task_code)} 检测报告</title>
<style>
@page {{ size: A4; margin: 16mm 14mm 14mm 14mm;
  @bottom-center {{ content: "E-AIGC · 第 " counter(page) " / " counter(pages) " 页"; font-size: 8pt; color: #8a8f98; }}
}}
* {{ box-sizing: border-box; }}
body {{ font-family: "Noto Sans CJK SC", "Noto Sans SC", sans-serif; color: #202124; font-size: 10pt; line-height: 1.65; margin: 0; }}
.brand {{ display: table; width: 100%; border-bottom: 2px solid #0b57d0; padding-bottom: 6px; margin-bottom: 14px; }}
.brand .l {{ display: table-cell; font-size: 15pt; font-weight: 700; color: #0b57d0; letter-spacing: .5px; }}
.brand .r {{ display: table-cell; text-align: right; font-size: 8.5pt; color: #6b7280; }}
h1 {{ font-size: 17pt; line-height: 1.35; margin: 6px 0 4px; }}
.meta {{ color: #5f6368; font-size: 9pt; margin-bottom: 12px; }}
.verdict {{ background: {bg}; border-left: 5px solid {color}; border-radius: 10px; padding: 12px 14px; margin: 8px 0 14px; }}
.verdict .score {{ font-size: 26pt; font-weight: 700; color: {color}; }}
.verdict .tag {{ display: inline-block; margin-left: 8px; padding: 2px 9px; border-radius: 999px; background: {color}; color: #fff; font-size: 9pt; vertical-align: 6px; }}
.verdict .txt {{ margin-top: 2px; font-size: 10pt; color: #3c4043; }}
.kpis {{ display: table; width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 0 14px -6px; }}
.kpis .k {{ display: table-cell; width: 25%; background: #f8fafd; border: 1px solid #e3e8ef; border-radius: 10px; padding: 8px 10px; }}
.kpis .v {{ font-size: 13pt; font-weight: 700; color: #0b57d0; }}
.kpis .n {{ font-size: 8pt; color: #6b7280; }}
h2 {{ font-size: 12pt; margin: 16px 0 6px; padding-bottom: 4px; border-bottom: 1px solid #e3e8ef; color: #0b57d0; }}
table.bars {{ width: 100%; border-collapse: collapse; margin-top: 4px; }}
table.bars td {{ padding: 2px 0; font-size: 8.5pt; vertical-align: middle; }}
.brange {{ width: 46px; color: #5f6368; }}
.btrack {{ padding-right: 8px !important; }}
table.btrack-in {{ width: 100%; border-collapse: collapse; }}
.btrack-in td {{ padding: 0 !important; height: 8px; }}
td.bfill {{ background: #0b57d0; border-radius: 4px; }}
td.bempty {{ background: #eef1f6; border-radius: 4px; }}
.bnum {{ width: 34px; text-align: right; color: #202124; font-weight: 600; }}
table.list {{ width: 100%; border-collapse: collapse; margin-top: 4px; }}
table.list th {{ background: #f1f4f9; font-size: 8.5pt; color: #3c4043; text-align: left; padding: 5px 6px; border-bottom: 1px solid #e3e8ef; }}
td.segname {{ width: 56px; white-space: nowrap; }}
table.list td {{ font-size: 9pt; padding: 5px 6px; border-bottom: 1px solid #f1f3f4; vertical-align: top; }}
td.seq {{ width: 34px; color: #5f6368; font-size: 8.5pt; }}
td.pp {{ width: 58px; text-align: right; font-weight: 600; }}
td.ptxt {{ line-height: 1.6; }}
.muted {{ color: #8a8f98; }}
.foot {{ margin-top: 18px; padding-top: 8px; border-top: 1px solid #e3e8ef; font-size: 8pt; color: #6b7280; line-height: 1.7; }}
.sec {{ page-break-inside: avoid; }}
</style></head><body>
<div class="brand"><div class="l">E-AIGC 检测报告</div><div class="r">Core v1.4 · {_e(report.get("engine"))}</div></div>
<h1>{_e(title or "未命名文档")}</h1>
<div class="meta">任务编码 {_e(task_code or "—")} · 作者 {_e(author or "—")} · 生成时间 {_e(ts)}</div>

<div class="verdict">
  <div><span class="score">{score:.1f}%</span><span class="tag">{_e(doc.get("label") or "")}</span></div>
  <div class="txt">判定：{_e(text)}　｜　置信度 {fmt(doc.get("confidence"))}</div>
</div>

<div class="kpis">
  <div class="k"><div class="v">{int(stats.get("chars") or doc.get("char_count") or 0)}</div><div class="n">文本字数</div></div>
  <div class="k"><div class="v">{int(stats.get("sentences") or dist.get("total") or 0)}</div><div class="n">句子总数</div></div>
  <div class="k"><div class="v">{fmt(dist.get("high_ratio"), "%")}</div><div class="n">高疑似句占比</div></div>
  <div class="k"><div class="v">{int(report.get("elapsed_ms") or 0)} ms</div><div class="n">检测耗时</div></div>
</div>

<div class="sec">
<h2>三轴信号</h2>
<table class="list"><tr>
  <th>语义判别轴 A（分类器）</th><th>结构规整轴 B（学习模型）</th><th>困惑度轴（PPL）</th><th>融合判定</th>
</tr><tr>
  <td>{fmt(axis_a, "%")}</td><td>{fmt(axis_b, "%")}</td><td>{fmt(axis_p)}</td><td>{score:.1f}%</td>
</tr></table>
</div>

<div class="sec">
<h2>AI 疑似度分布（按句 10 档）</h2>
{_bars(dist)}
<div class="muted" style="font-size:8.5pt;margin-top:4px">均值 {fmt(dist.get("mean"))}%　高疑似 {int(dist.get("high") or 0)} 句　中疑似 {int(dist.get("mid") or 0)} 句　低疑似 {int(dist.get("low") or 0)} 句</div>
</div>

<div class="sec">
<h2>分段判定</h2>
<table class="list"><tr><th>段落</th><th>疑似度</th><th>摘要</th></tr>
{''.join(seg_rows)}
</table>
</div>

<div class="sec">
<h2>逐句疑似度（前 400 句）</h2>
<table class="list"><tr><th>#</th><th>句子</th><th>疑似度</th></tr>
{''.join(rows)}
</table>
</div>

<div class="foot">
本报告由 E-AIGC Core v1.4 引擎生成，检测结果基于统计特征与学习模型的概率融合，仅供参考，不构成学术不端认定。
报告文件已加密：打开无需密码，编辑 / 修改需使用报告所有者密码。文档哈希与任务编码可用于溯源核验。
</div>
</body></html>"""


def encrypt_pdf(data: bytes, owner_password: str) -> bytes:
    """AES-256 加密：user 密码为空（任何人可打开），owner 密码控制修改权限。"""
    import pikepdf
    pdf = pikepdf.open(io.BytesIO(data))
    out = io.BytesIO()
    perms = pikepdf.Permissions(
        print_lowres=True,
        print_highres=True,
        extract=True,
        accessibility=True,
        modify_annotation=False,
        modify_other=False,
        modify_form=False,
    )
    pdf.save(
        out,
        encryption=pikepdf.Encryption(owner=owner_password, user="", R=6, allow=perms),
        linearize=False,
    )
    return out.getvalue()
