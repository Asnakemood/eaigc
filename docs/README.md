# 文档索引

建议阅读顺序：先 README 了解能做什么，再按角色选文档。

## 使用者

| 文档 | 内容 |
| --- | --- |
| [README](../README.md) | 完整说明：功能、原理概要、判定口径、快速开始、接口、配置、局限、许可 |
| [docs/faq.md](faq.md) | 常见问题：准确率、能否作处分依据、如何接自己的模型 |
| [docs/api.md](api.md) | 引擎 HTTP 接口字段与错误码 |
| [Wiki](https://github.com/Asnakemood/eaigc/wiki) | 原理专题，比 docs 更细，含公式与推导 |

## 部署者

| 文档 | 内容 |
| --- | --- |
| [docs/deploy.md](deploy.md) | 生产部署、升级、备份、故障排查 |
| [deploy/README-deploy.md](../deploy/README-deploy.md) | 一键脚本的参数与行为 |
| [site/README.md](../site/README.md) | 平台目录、路由、数据库 |
| [site/docs/hardening.md](../site/docs/hardening.md) | 上线加固清单 |

## 开发者

| 文档 | 内容 |
| --- | --- |
| [docs/architecture.md](architecture.md) | 模块划分、数据流、扩展点 |
| [docs/algorithm.md](algorithm.md) | 特征、融合、校准、阈值、评测方法 |
| [engine/README.md](../engine/README.md) | 引擎内部结构与调试入口 |
| [data/README.md](../data/README.md) | 数据集字段、来源与偏差 |

## 合规

| 文档 | 内容 |
| --- | --- |
| [docs/compliance.md](compliance.md) | 定位、反对用途、个人信息、未成年人、免责 |
| [NOTICE.md](../NOTICE.md) | 代码 / 模型 / 数据的分层许可 |
| [data/LICENSE-DATA.md](../data/LICENSE-DATA.md) | 数据许可与移除渠道 |

文档与代码不一致时，以仓库当前代码与 `engine/core_v2/model_policy.json` 为准；发现偏差请提 Issue。
