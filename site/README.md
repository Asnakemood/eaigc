# 平台（PHP 单文件应用）

`index.php` + `console.php` 构成完整站点，不依赖框架与构建工具，适合宝塔 / LNMP 直接部署。

## 文件

| 文件 | 作用 |
| --- | --- |
| `index.php` | 首页、功能介绍、定价、FAQ、联系页 |
| `console.php` | 登录、创建任务、任务列表、报告、工单、设置、管理后台 |
| `schema.sql` | 7 张表：users / email_codes / tasks / tickets / ticket_messages / login_attempts / admin_logs |
| `.env.example` | 配置模板（复制为 `.env`） |
| `docs/nginx.conf.example` | Nginx 站点配置 |
| `docs/detect-api.md` | 平台与引擎的接口契约 |
| `docs/hardening.md` | 上线加固清单 |
| `docs/assets/` | 界面截图 |

## 路由（`?p=`）

```
login  sendcode  logout  complete
create  tasks    report   pdf
tickets ticket   settings avatar
admin  admin_users  admin_tasks  admin_report  admin_tickets  admin_ticket  admin_logs
```

未登录访问受保护路由会跳转 `?p=login`；`admin*` 额外校验 `role=admin`。

## 关键约束

- PHP ≥ 8.2.35，MySQL ≥ 8.0.36，字符集 `utf8mb4`。
- Web 根指向本目录，但必须禁止直接访问 `.env`、`uploads/`、`logs/`、`docs/`。
- `.env` 由安装向导或手工生成，`APP_KEY` 用于签名，泄漏须立即轮换。
- 业务队列依赖 `php console.php cron` 每分钟执行。
- 报告 PDF 由引擎生成，平台只做鉴权与转发，不在 PHP 内渲染。

## 本地调试

```bash
php -S 127.0.0.1:8080 -t .
```

内置服务器仅用于调试；生产请用 Nginx + PHP-FPM，并按 `docs/nginx.conf.example` 配置。

## 安全

上线前逐项核对 `docs/hardening.md`：TLS、HSTS、禁用目录、上传白名单、数据库最小权限、后台审计、日志轮转、备份与恢复演练。
