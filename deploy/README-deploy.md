# 一键部署包说明

面向宝塔面板（Nginx + PHP 8.2）或标准 LNMP 的部署脚本。只新增本域名自己的站点目录与 vhost，不改动同机其他站点、主 `nginx.conf` 与其他数据库。

## 包内文件

```
deploy.sh            一键部署脚本（宝塔 / 标准 LNMP 自适应）
../site/index.php    首页
../site/console.php  控制台 + 后台（?p= 路由）
../site/schema.sql   数据库结构（7 表）
../site/.env.example 配置模板
../site/docs/        Nginx 示例 / 引擎接口契约 / 加固清单 / 截图
```

证书不在仓库内：脚本使用服务器上已有的证书路径（`/www/server/panel/vhost/cert/$DOMAIN/`），没有则由面板申请或手工放置 `fullchain.pem` / `privkey.pem`。

## 部署步骤

1. **DNS**：给目标域名加一条 A 记录，指向你的服务器公网 IP。
2. **上传**：把仓库放到服务器，例如 `/root/eaigc`。
3. **执行**：

   ```bash
   cd /root/eaigc/deploy
   DOMAIN=eaigc.example.com \
   ADMIN_EMAIL=you@example.com \
   SMTP_HOST=smtp.qq.com SMTP_PORT=465 SMTP_USER=you@qq.com SMTP_PASS='邮箱授权码' \
   GEETEST_ID=你的极验ID GEETEST_KEY=你的极验KEY \
   MYSQL_ROOT_PASS='你的MySQL root密码' \
   bash deploy.sh
   ```

   不带 `MYSQL_ROOT_PASS` 也可以：脚本先部署文件与 vhost，再通过浏览器完成数据库安装。
4. **验收**：
   - `https://你的域名/` 首页
   - `https://你的域名/console.php?p=login` 控制台
   - 用 `ADMIN_EMAIL` 收验证码登录，自动成为管理员
   - 后台确认引擎连通

## 脚本做了什么

- 站点目录 `/www/wwwroot/$DOMAIN`（已有内容先整体备份为 `.bak.<时间戳>`，不删除别人的文件）
- 写独立 vhost：80→443、HSTS、拒绝 `uploads/ logs/ docs/ .env` 直接访问、只允许 `index.php` 与 `console.php` 执行 PHP
- 建库 `eaigc` + 最小权限账号，导入 schema，生成 `.env`（管理员邮箱、SMTP、极验）
- 写 crontab：`* * * * * php /www/wwwroot/$DOMAIN/console.php cron`
- `nginx -t` + reload、`php -l`、本地 HTTPS 自检

## 引擎

脚本只部署站点，不部署 Python 引擎。引擎按 `docs/deploy.md` 单独安装，然后：

```dotenv
DETECT_API_URL=http://127.0.0.1:8100
DETECT_API_KEY=<与 EAIGC_ENGINE_TOKEN 相同>
```

引擎守护建议用 systemd：

```ini
[Unit]
Description=E-AIGC Engine
After=network.target
[Service]
WorkingDirectory=/srv/eaigc-engine
Environment=EAIGC_ENGINE_TOKEN=change-me
ExecStart=/srv/eaigc-engine/venv/bin/uvicorn eaigc_api:app --host 127.0.0.1 --port 8100 --workers 1
Restart=always
[Install]
WantedBy=multi-user.target
```

## 凭据

仓库与脚本中**不含**任何真实域名、IP、SMTP 授权码、极验密钥或证书私钥。所有敏感配置通过环境变量传入，`.env` 生成后权限设为 600，且被 Nginx 拒绝访问。
