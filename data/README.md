# E-AIGC 数据集（v1.4）

全部为中文文本二分类数据：`label = 0` 人类写作，`label = 1` AI 生成。共 79,496 条文档 / 句级样本 + 特征与校准文件，约 40MB。

数据用于复现 `engine/core_v2/` 的特征、三轴校准与长度分档阈值；不包含模型权重。

## 一、文件清单

| 文件 | 规模 | 大小 | 内容 | sha256（前 16 位） |
| --- | --- | --- | --- | --- |
| `samples.jsonl` | 20,900 | 9.92 MB | 文档级主库（人 10,500 / AI 10,400），91–418 字 | `080a0223cb4a6a27` |
| `short_ds.jsonl` | 20,869 | 9.89 MB | 短文本主库（≤300 字） | `2e6dbc9b9d0ca851` |
| `long_ds.jsonl` | 2,738 | 7.56 MB | 长文（880–2,500 字，人 1,441 / AI 1,297） | `9b2e9cb92b5900da` |
| `sent2_ds.jsonl` | 20,000 | 3.73 MB | 句级样本（人 / AI 各 1 万） | `e38e1003f083c4cd` |
| `sent3_ds.jsonl` | 14,989 | 2.93 MB | 去泄漏版句级集 | `fa4bc48cd5076db6` |
| `train_subset.json` | 5,337 | 2.09 MB | 分层抽样（0–100 全取、100–300 抽 4,300、300–800 取 31），含原文 | `1ddf5019689fbbd3` |
| `train_sub_fast.jsonl` | 5,337 | 0.44 MB | 上表的三轴特征（stack / ppl / reg） | `2313e1b9d143edc4` |
| `all_fast.jsonl` | 20,900 | 0.21 MB | 全量文档三轴特征 | `ad60009aca4301e7` |
| `axes.npz` | 20,900 | 0.98 MB | 全量轴值：`S` stack、`R` 规整度、`PP` 困惑度、`y` 标签、`ids` | `12aa830dba177483` |
| `long_axes.npz` | 2,738 | 0.13 MB | 长文生产口径：`X`(stack/ppl/reg/len)、`y`、`f`(fused) | `2a61444a58ae7f37` |
| `final_long_fast.jsonl` | 2,738 | 0.32 MB | 长文 P32 口径三轴与分数（v1.4 复核） | `55fb690b083ec109` |
| `final_mid_fast.jsonl` | 600 | 0.07 MB | 300–800 字真实连续片段（人 / AI 各 300） | `825a07d6b5ae4917` |
| `v29_mid.jsonl` | 600 | 0.04 MB | 中段样本生产口径分数 | `e1451e2f71a8a852` |
| `final_adv_fast.jsonl` | 1,000 | 0.12 MB | Humanizer 规则改写样本三轴特征 | `41b2a3ec7b909f88` |
| `v29_adv.jsonl` | 300 | 0.02 MB | 改写样本生产口径分数（含 1/5 二次改写） | `56822b97a8f1c229` |
| `sent2_ppl0.jsonl` | 7,135 | 0.31 MB | 句 PPL 主批 1/3 | `05fde6b773c899d7` |
| `sent2_ppl1.jsonl` | 7,135 | 0.32 MB | 句 PPL 主批 2/3 | `2c846b2f7b6d2562` |
| `sent2_ppl2.jsonl` | 5,037 | 0.29 MB | 句 PPL 主批 3/3 | `2528f7b8ed56d614` |
| `sent2_ppl_fill.jsonl` | 725 | 0.03 MB | 句 PPL 补跑，覆盖 100% | `815822de1636dc12` |
| `sent_ppl.jsonl` | — | 0.16 MB | 早期句级 PPL 结果 | `a3042e33ce1029cb` |

## 二、字段

`samples.jsonl` / `short_ds.jsonl`

```json
{"id":"E020900","text":"……","label":"0","generator":"human",
 "source":"wiki:zh","domain":"百科","lang":"zh","chars":"105"}
```

| 字段 | 说明 |
| --- | --- |
| `id` | 样本编号，`E` 开头为文档级 |
| `text` | 正文（已清洗，保留原始标点） |
| `label` | `0` 人类 / `1` AI（JSONL 中为字符串） |
| `generator` | `human` / `chatgpt` / `qwen1.5-7b` |
| `source` | `wiki:zh`、`hc3:*`、`lastde:*`、`readme:github` |
| `domain` | 百科、通用、医疗、财经、法律、教育、文艺、技术 |
| `lang` | 目前均为 `zh` |
| `chars` | 中文字符数 |

`sent2_ds.jsonl` / `sent3_ds.jsonl`：`{"sid","label","domain","sent"}`。

特征文件：`stack`（结构轴概率）、`ppl`（困惑度分位，越大越像人写）、`reg`（文体规整度）、`fused`、`score`（0–100）。

## 三、来源与许可

| 来源 | 占比 | 许可 | 说明 |
| --- | --- | --- | --- |
| 中文维基百科正文 | 5,063 | CC BY-SA 4.0 | 人类写作，已按段落截取 |
| HC3-Chinese（`hc3:*`） | 15,359 | CC BY-SA 4.0 | 人 / ChatGPT 配对问答，含百科、开放问答、心理、医疗、金融、法律、NLP |
| Lastde 检测器样本（`lastde:*`） | 464 | 见原仓库 | Qwen1.5-7b 生成 / 人类对照 |
| GitHub 中文 README | 14 | 各仓库原许可 | 仅作长尾补充 |

- 数据集整体按 **CC BY-SA 4.0** 提供，使用时须署名并相同方式共享；这与代码的 CC BY-NC-SA 4.0 是两套许可，数据不因放入本仓库而改变许可。
- 如你是权利人且不希望文本被收录，提交 Issue，我们会在下一次数据版本中移除。
- 数据不含姓名、学号、联系方式等个人信息；正文中的机构名、地名均为公开语料原文。

## 四、已知偏差（务必阅读）

1. 长文与 300–800 字片段同源于同一长文生成池，**不是独立外部语料**；阈值在该池内校准，换域必须重标。
2. 1,000 篇对抗样本由 `humanizer.py` 规则改写，属「机械改写」，不能代表真人改写。
3. 短档（≤100 字）人类误报率约 17.1%，只作提示，不作定性。
4. 句级 20,000 句与文档级 20,900 条存在同源，跨集指标不可相加。
5. AI 侧以 ChatGPT 为主，新一代模型与中文网络语料覆盖不足；教育、法律域误报偏高（法律小样本曾达 33% 量级）。

## 五、加载示例

```python
import json

def load(path):
    with open(path, encoding="utf-8") as f:
        return [json.loads(line) for line in f]

rows = load("data/samples.jsonl")
print(len(rows), rows[0]["label"], rows[0]["domain"])
```

复现训练与校准：

```bash
export EAIGC_DATA=$PWD/data/samples.jsonl
cd engine && python -m core_v2.stack    # 需要 numpy / scikit-learn
```

## 六、引用

```text
E-AIGC Dataset v1.4 (2026). Asnakemood. https://gitee.com/asnakemood/eaigc
```
