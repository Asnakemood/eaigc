# 部署指南

## 1. 环境要求

| 组件 | 版本 | 说明 |
| --- | --- | --- |
| Linux | 任意主流发行版 | 本文以 Debian / 宝塔为例 |
| Nginx | 1.20+ | TLS、静态资源、禁止敏感目录 |
| PHP | 8.2.35+ | 需 `pdo_mysql`、`curl`、`mbstring`、`openssl`、`fileinfo` |
| MySQL | 8.0.36+ | utf8mb4，InnoDB |
| Python | 3.12 | 引擎，CPU 可运行 |
| 内存 | ≥ 8GB | 开启 PPL 轴时 Qwen2.5-0.5B 常驻约 1.5GB |
| Chromium | Playwright 自带 | 仅生成 PDF 报告需要 |

## 2. 引擎部署

```bash
sudo mkdir -p /srv/eaigc-engine && cd /srv/eaigc-engine
# 上传/解压 engine/ 内容到当前目录，保持 eaigc_api.py 与 core_v2/ 同级
python3.12 -m venv venv
./venv/bin/pip install torch --index-url https://download.pytorch.org/whl/cpu
./venv/bin/pip install -r requirements.txt
./venv/bin/playwright install chromium
./venv/bin/playwright install-deps chromium   # Debian/Ubuntu

# 模型（约 870MB）与 PPL 模型（可选）
./venv/bin/python scripts/fetch_models.py models
huggingface-cli download Qwen/Qwen2.5-0.5B --local-dir data/lm05
```

环境变量（写进 systemd 或启动脚本）：

| 变量 | 必填 | 默认 | 说明 |
| --- | --- | --- | --- |
| `EAIGC_ENGINE_TOKEN` | 生产必填 | 空 | 与站点 `DETECT_API_KEY` 一致 |
| `EAIGC_PROFILE` | 否 | `balanced` | `balanced` / `structure` / `likelihood` |
| `EAIGC_MODELS_DIR` | 否 | `./models` | zhv2、env2 所在目录 |
| `EAIGC_LM_DIR` | 否 | `./data/lm05` | Qwen2.5-0.5B 目录 |
| `EAIGC_LM_THREADS` | 否 | `4` | torch CPU 线程数 |
| `EAIGC_REF_CORPUS` | 否 | `./corpus` | 参考语料目录，`os.pathsep` 分隔 |
| `EAIGC_V27` | 否 | `1` | 关闭三轴校准用 `0` |
| `EAIGC_V30` | 否 | `0` | 启用 v3.0 模型需显式设 `1` |
| `EAIGC_CHAPTER_FALLBACK` | 否 | `1` | 通用标题切章开关 |

systemd 示例：

```ini
[Unit]
Description=E-AIGC Engine
After=network.target

[Service]
WorkingDirectory=/srv/eaigc-engine
Environment=EAIGC_ENGINE_TOKEN=change-me
Environment=EAIGC_LM_DIR=/srv/eaigc-engine/data/lm05
ExecStart=/srv/eaigc-engine/venv/bin/uvicorn eaigc_api:app --host 127.0.0.1 --port 8100 --workers 1
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

健康检查：

```bash
curl -s -H "X-Engine-Token: change-me" http://127.0.0.1:8100/health
```

## 3. 平台部署

```bash
sudo mkdir -p /www/wwwroot/eaigc.example.com
# 上传 site/ 下所有文件到该目录
cp .env.example .env
```

`.env` 至少填：

```dotenv
APP_KEY=<php -r "echo bin2hex(random_bytes(32));">
DB_HOST=127.0.0.1
DB_NAME=eaigc
DB_USER=eaigc_app
DB_PASS=<强密码>
ADMIN_EMAILS=you@example.com
DETECT_API_URL=http://127.0.0.1:8100
DETECT_API_KEY=<与 EAIGC_ENGINE_TOKEN 相同>
```

建库：

```bash
mysql -uroot -e "CREATE DATABASE eaigc DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -uroot -e "CREATE USER 'eaigc_app'@'127.0.0.1' IDENTIFIED BY '强密码'; GRANT SELECT,INSERT,UPDATE,DELETE ON eaigc.* TO 'eaigc_app'@'127.0.0.1';"
mysql -uroot eaigc < schema.sql
```

Nginx：参考 `site/docs/nginx.conf.example`，核心几条：

```nginx
root /www/wwwroot/eaigc.example.com;
index index.php;

location ~ ^/(\.env|uploads|logs|docs|certs) { deny all; return 404; }
location ~ ^/(index|console)\.php$ {
    include fastcgi_params;
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}
location / { try_files $uri $uri/ =404; }
```

定时任务（业务队列）：

```cron
* * * * * php /www/wwwroot/eaigc.example.com/console.php cron
```

首次用 `ADMIN_EMAILS` 中的邮箱登录，会自动获得管理员角色。登录后到「后台 → 系统」确认引擎连通。

## 4. 一键部署脚本

`deploy/deploy.sh` 适用于宝塔或标准 LNMP，行为：

1. 探测 Nginx / PHP 路径，建站点目录（已有内容先备份为 `.bak.<时间戳>`）；
2. 写入证书与独立 vhost：80→443、HSTS、拒绝敏感目录、只放行两个 PHP 入口；
3. 可选建库、导入 schema、生成 `.env`；
4. 写 cron（业务队列 + 引擎守护）；
5. `nginx -t`、`php -l`、本地 HTTPS 自检。

```bash
cd deploy
DOMAIN=eaigc.example.com \
ADMIN_EMAIL=you@example.com \
SMTP_HOST=smtp.qq.com SMTP_PORT=465 SMTP_USER=you@qq.com SMTP_PASS='授权码' \
GEETEST_ID=xxx GEETEST_KEY=xxx \
MYSQL_ROOT_PASS='root密码' \
bash deploy.sh
```

脚本不会改动同机其他站点、主 `nginx.conf` 或其他数据库。所有凭据通过环境变量传入，仓库不含真实密钥。

## 5. 升级与回滚

- 站点：覆盖 `index.php` / `console.php`，先备份；数据库结构变更用 `ALTER TABLE`，见 `CHANGELOG.md`。
- 引擎：覆盖 `engine/`（保留 `models/`、`data/`、`venv/`），重启服务；模型文件版本变化时同步替换 `core_v2/model_v*.json`。
- 回滚：站点与引擎都按日期留 `.bak` 包；数据库升级前 `mysqldump`。

## 6. 常见故障

| 现象 | 排查 |
| --- | --- |
| 任务一直 `pending` | `.env` 是否配置引擎；`console.php cron` 是否在跑；引擎 `/health` |
| 报告页 500 | 查看 PHP 错误日志；`storage/` 是否可写；报告 JSON 是否超 2MB |
| PDF 生成失败 | Playwright 是否装了 chromium 与系统依赖；字体是否装 `fonts-noto-cjk` |
| 分数恒为某个值 | `EAIGC_LM_DIR` 路径错误导致 PPL 常数化；看 `/health` 的 `lm_dir` |
| 引擎 OOM | 降 `EAIGC_LM_THREADS`，或关闭 PPL 轴（不设 `EAIGC_LM_DIR`） |
| 登录收不到验证码 | SMTP 授权码 / 端口 465 SSL；`login_attempts` 是否触发限频 |
