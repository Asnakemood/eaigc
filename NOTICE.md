# 第三方组件与数据许可说明

本仓库代码采用 [MIT](LICENSE)。但以下资产由第三方提供或来自第三方语料，**不适用 MIT**，需分别遵守其许可。

## 1. 代码

`engine/`、`site/`、`deploy/`、`docs/` 下的原创代码与文档：MIT，Copyright © 2026 Asnakemood。

你可以自由使用、修改、分发、商用、私有部署，只需保留版权声明与许可声明。

## 2. 模型权重

| 模型 | 位置 | 许可 | 来源 |
| --- | --- | --- | --- |
| zhv2 | [eaigc-model-zhv2](https://github.com/Asnakemood/eaigc-model-zhv2) | Apache-2.0 | `yuchuantian/AIGC_detector_zhv2` |
| env2 | [eaigc-model-env2](https://github.com/Asnakemood/eaigc-model-env2) | Apache-2.0 | `yuchuantian/AIGC_detector_env2` |
| Qwen2.5-0.5B | 不随仓库分发 | Apache-2.0 | 阿里巴巴通义千问团队 |

模型权重版权归原作者，本仓库仅做镜像与分片打包。商用或再分发时请保留其许可与版权声明。

## 3. 数据集

`data/` 下的文本数据：**CC BY-SA 4.0**，详情见 [data/LICENSE-DATA.md](data/LICENSE-DATA.md)。

上游包括中文维基百科（CC BY-SA 4.0）、HC3-Chinese（CC BY-SA 4.0）、Lastde 样本与少量 GitHub README。数据许可与代码的 MIT 相互独立，MIT 不覆盖数据。

## 4. 前端与文档中的第三方资源

- 字体、图标若来自第三方，以各自许可为准；
- 界面截图中的品牌名、机构名仅用于说明，不代表其背书。

## 5. 免责

本项目按「现状」提供，不附带任何明示或默示担保。检测结果是统计信号，不是学术不端认定依据；因使用本项目产生的处分、纠纷、数据或经济损失，作者不承担责任。详见 [docs/compliance.md](docs/compliance.md)。
