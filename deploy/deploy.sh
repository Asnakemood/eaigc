#!/usr/bin/env bash
# ============================================================
# E-AIGC 一键部署脚本（宝塔 / LNMP）
# 适用：宝塔面板（Nginx + PHP 8.2）或标准 LNMP
# 只新增/覆盖本域名自己的站点目录与 vhost，不触碰服务器上其他项目
#
# 用法（在服务器上，root）：
#   bash deploy.sh                     # 部署文件+SSL+站点，数据库交由 install.php 完成
#   MYSQL_ROOT_PASS='xxx' bash deploy.sh   # 连数据库一起自动建库导表并生成 .env
# ============================================================
set -euo pipefail

DOMAIN="${DOMAIN:-eaigc.example.com}"
APP_NAME="E-AIGC"
APP_DIR="/www/wwwroot/${DOMAIN}"
BUNDLE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TS="$(date +%Y%m%d%H%M%S)"

# 以下配置全部由环境变量注入，仓库内不留任何真实凭据
ADMIN_EMAIL="${ADMIN_EMAIL:-admin@example.com}"
SMTP_HOST="${SMTP_HOST:-smtp.qq.com}"
SMTP_PORT="${SMTP_PORT:-465}"
SMTP_USER="${SMTP_USER:-}"
SMTP_PASS="${SMTP_PASS:-}"
GEETEST_ID="${GEETEST_ID:-}"
GEETEST_KEY="${GEETEST_KEY:-}"

log() { printf '\033[1;32m[deploy]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[warn]\033[0m %s\n' "$*"; }
die() { printf '\033[1;31m[error]\033[0m %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = "0" ] || die "请用 root 运行"

# ---------- 1. 环境探测 ----------
if [ -d /www/server/panel ]; then
  WEB_KIND="bt"
  VHOST_DIR="/www/server/panel/vhost/nginx"
  CERT_DIR="/www/server/panel/vhost/cert/${DOMAIN}"
  NGINX_BIN="/www/server/nginx/sbin/nginx"
  [ -x "$NGINX_BIN" ] || NGINX_BIN="$(command -v nginx || true)"
  RUN_USER="www"
  PHP_BIN="$(ls -1 /www/server/php/8*/bin/php 2>/dev/null | sort -V | tail -1)"
  [ -n "${PHP_BIN:-}" ] || PHP_BIN="$(command -v php || true)"
else
  WEB_KIND="std"
  VHOST_DIR="/etc/nginx/conf.d"
  CERT_DIR="/etc/nginx/ssl/${DOMAIN}"
  NGINX_BIN="$(command -v nginx || true)"
  RUN_USER="www-data"
  PHP_BIN="$(command -v php || true)"
fi
[ -n "${NGINX_BIN:-}" ] || die "未找到 nginx"
[ -n "${PHP_BIN:-}" ] || die "未找到 php"

PHP_VER="$("$PHP_BIN" -r 'echo PHP_VERSION;')"
log "PHP: ${PHP_BIN} (${PHP_VER})"
"$PHP_BIN" -r 'exit(version_compare(PHP_VERSION, "8.2.35", ">=") ? 0 : 1);' \
  || warn "PHP 低于 8.2.35，请升级（PHP2Shell 修复版本会后才安全），否则可能被利用"

# PHP-FPM sock：宝塔在 /tmp/php-cgi-82.sock，标准在 /run/php/php8.2-fpm.sock
if [ -S /tmp/php-cgi-82.sock ]; then
  FPM_SOCK="/tmp/php-cgi-82.sock"
elif [ -S /run/php/php8.2-fpm.sock ]; then
  FPM_SOCK="/run/php/php8.2-fpm.sock"
else
  FPM_SOCK="$(ls -1 /tmp/php-cgi-*.sock 2>/dev/null | head -1)"
  [ -n "${FPM_SOCK:-}" ] || FPM_SOCK="unix:/run/php/php8.2-fpm.sock"
fi
case "$FPM_SOCK" in unix:*) ;; *) FPM_SOCK="unix:${FPM_SOCK}";; esac
log "FPM: ${FPM_SOCK}"

# ---------- 2. 站点目录 ----------
mkdir -p "$APP_DIR"
if [ -n "$(ls -A "$APP_DIR" 2>/dev/null)" ]; then
  BAK="${APP_DIR}.bak.${TS}"
  warn "目录已存在且非空，先整体备份到 ${BAK}"
  mv "$APP_DIR" "$BAK" && mkdir -p "$APP_DIR"
fi

install -m 0644 "$BUNDLE/site/index.php"    "$APP_DIR/index.php"
install -m 0644 "$BUNDLE/site/console.php"  "$APP_DIR/console.php"
install -m 0644 "$BUNDLE/site/schema.sql"   "$APP_DIR/schema.sql"
install -m 0600 "$BUNDLE/site/.env.example" "$APP_DIR/.env.example"
if [ -d "$BUNDLE/site/docs" ]; then
  rm -rf "$APP_DIR/docs" && cp -r "$BUNDLE/site/docs" "$APP_DIR/docs"
  chmod -R 0644 "$APP_DIR/docs"; find "$APP_DIR/docs" -type d -exec chmod 0755 {} +
fi
mkdir -p "$APP_DIR/uploads/tasks" "$APP_DIR/uploads/tmp" "$APP_DIR/uploads/avatars" "$APP_DIR/logs"
for d in "$APP_DIR" "$APP_DIR/uploads" "$APP_DIR/uploads/tasks" "$APP_DIR/uploads/tmp" "$APP_DIR/uploads/avatars" "$APP_DIR/logs"; do
  touch "$d/index.html"
done
# 上传/日志目录禁执行（Apache 兜底；Nginx 由 vhost 规则封死）
for d in "$APP_DIR/uploads" "$APP_DIR/uploads/tasks" "$APP_DIR/uploads/tmp" "$APP_DIR/uploads/avatars" "$APP_DIR/logs"; do
  printf '<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n' > "$d/.htaccess"
done
log "文件已就位：$APP_DIR"

# ---------- 3. SSL 证书 ----------
mkdir -p "$CERT_DIR"
install -m 0644 "$BUNDLE/certs/fullchain.pem" "$CERT_DIR/fullchain.pem"
install -m 0600 "$BUNDLE/certs/privkey.pem"   "$CERT_DIR/privkey.pem"
"$PHP_BIN" -r '
$c = file_get_contents($argv[1]); $k = openssl_pkey_get_public($c);
$p = openssl_pkey_get_private(file_get_contents($argv[2]));
$ok = $k && $p && openssl_pkey_get_details($p)["key"] === openssl_pkey_get_details($k)["key"];
exit($ok ? 0 : 1);
' "$CERT_DIR/fullchain.pem" "$CERT_DIR/privkey.pem" || die "证书与私钥不匹配，请重新上传证书"
log "证书就位：$CERT_DIR（通配证书，覆盖 ${DOMAIN}）"

# ---------- 4. Nginx vhost ----------
NGINX_VER="$("$NGINX_BIN" -v 2>&1 | sed -E 's/.*nginx\/([0-9.]+).*/\1/')"
HTTP2_DIRECTIVE=""
if [ "$(printf '%s\n1.25.1\n' "$NGINX_VER" | sort -V | head -1)" != "$NGINX_VER" ]; then
  HTTP2_DIRECTIVE="http2 on;"
fi
log "nginx ${NGINX_VER}（http2 指令：${HTTP2_DIRECTIVE:-兼容模式}）"

VHOST="${VHOST_DIR}/${DOMAIN}.conf"
mkdir -p "$VHOST_DIR"
cat > "$VHOST" <<NGINX
# E-AIGC · ${DOMAIN}（由 deploy.sh 生成，${TS}）
server {
    listen 80;
    listen [::]:80;
    server_name ${DOMAIN};
    return 301 https://\$host\$request_uri;
}
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    ${HTTP2_DIRECTIVE}
    server_name ${DOMAIN};

    root ${APP_DIR};
    index index.php console.php;
    client_max_body_size 12m;

    ssl_certificate     ${CERT_DIR}/fullchain.pem;
    ssl_certificate_key ${CERT_DIR}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384;
    ssl_prefer_server_ciphers on;
    ssl_session_cache shared:SSL:10m;
    ssl_session_timeout 10m;

    add_header Strict-Transport-Security "max-age=31536000" always;

    # 敏感路径与目录：一律拒绝
    location ~ /\.            { deny all; }
    location = /install.lock  { deny all; }
    location ~* \.(sql|md|log|lock|ini|sh|example)$ { deny all; }
    location ^~ /uploads/     { deny all; }
    location ^~ /logs/        { deny all; }
    location ^~ /docs/        { deny all; }

    # 仅允许两个入口脚本执行 PHP（防上传目录 getshell、防旁路文件）
    location = /index.php {
        include fastcgi_params;
        fastcgi_pass ${FPM_SOCK};
        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
        fastcgi_param HTTPS on;
        fastcgi_read_timeout 60s;
    }
    location = /console.php {
        include fastcgi_params;
        fastcgi_pass ${FPM_SOCK};
        fastcgi_param SCRIPT_FILENAME \$document_root/console.php;
        fastcgi_param HTTPS on;
        fastcgi_read_timeout 60s;
    }
    location ~ \.php\$ { deny all; }

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~* \.(png|jpg|jpeg|webp|svg|ico|css|js)\$ {
        expires 7d;
        access_log off;
        try_files \$uri =404;
    }
}
NGINX

"$NGINX_BIN" -t || die "nginx 配置校验失败，请检查 $VHOST"
if [ "$WEB_KIND" = "bt" ]; then /etc/init.d/nginx reload >/dev/null 2>&1 || "$NGINX_BIN" -s reload; else systemctl reload nginx || "$NGINX_BIN" -s reload; fi
log "vhost 已生效：$VHOST"

# 权限
if id "$RUN_USER" >/dev/null 2>&1; then
  chown -R "${RUN_USER}:${RUN_USER}" "$APP_DIR"
fi
chmod 644 "$APP_DIR"/*.php
[ -f "$APP_DIR/.env" ] && chmod 600 "$APP_DIR/.env"
chmod -R 750 "$APP_DIR/uploads" "$APP_DIR/logs"

# ---------- 5. 数据库（可选，给到 root 密码即全自动） ----------
ROOT_PASS="${MYSQL_ROOT_PASS:-}"
if [ -z "$ROOT_PASS" ] && [ -f /www/server/panel/config/mysql_root_pwd ]; then
  ROOT_PASS="$(cat /www/server/panel/config/mysql_root_pwd 2>/dev/null || true)"
fi
if [ -z "$ROOT_PASS" ]; then
  warn "未提供 MySQL root 密码，跳过建库。请浏览器打开 https://${DOMAIN}/install.php 完成安装后删除该文件。"
else
  DB_NAME="eaigc"
  DB_USER="eaigc_app"
  DB_PASS="$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-24)"
  MYSQL="mysql -uroot -p${ROOT_PASS}"
  $MYSQL -e "CREATE DATABASE IF NOT EXISTS ${DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  $MYSQL -e "CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
             ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
             GRANT SELECT,INSERT,UPDATE,DELETE ON ${DB_NAME}.* TO '${DB_USER}'@'localhost';
             FLUSH PRIVILEGES;" 2>/dev/null \
  || $MYSQL -e "CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
               GRANT SELECT,INSERT,UPDATE,DELETE ON ${DB_NAME}.* TO '${DB_USER}'@'127.0.0.1';
               FLUSH PRIVILEGES;"
  $MYSQL "${DB_NAME}" < "$APP_DIR/schema.sql"
  APP_KEY="$(openssl rand -hex 32)"
  cat > "$APP_DIR/.env" <<ENV
APP_NAME=${APP_NAME}
APP_ENV=production
APP_DEBUG=false
APP_KEY=${APP_KEY}
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASS=${DB_PASS}
SMTP_HOST=${SMTP_HOST}
SMTP_PORT=${SMTP_PORT}
SMTP_USER=${SMTP_USER}
SMTP_PASS=${SMTP_PASS}
SMTP_FROM_NAME=${APP_NAME}
ADMIN_EMAILS=${ADMIN_EMAIL}
GEETEST_ID=${GEETEST_ID}
GEETEST_KEY=${GEETEST_KEY}
DETECT_API_URL=
DETECT_API_KEY=
ENV
  chmod 600 "$APP_DIR/.env"
  printf 'installed_at=%s\ndeploy=script\n' "$(date -Iseconds)" > "$APP_DIR/install.lock"
  chown "${RUN_USER}:${RUN_USER}" "$APP_DIR/.env" 2>/dev/null || true
  log "数据库 ${DB_NAME} 已建好，.env 已生成（管理员邮箱 ${ADMIN_EMAIL}）"
fi

# ---------- 6. 队列维护计划任务 ----------
CRON_LINE="* * * * * ${PHP_BIN} ${APP_DIR}/console.php cron >> ${APP_DIR}/logs/cron.log 2>&1"
( crontab -l 2>/dev/null | grep -vF "${APP_DIR}/console.php cron" ; echo "$CRON_LINE" ) | crontab -
log "crontab 已写入队列维护任务"

# ---------- 7. 落地自检 ----------
"$PHP_BIN" -l "$APP_DIR/index.php" >/dev/null && "$PHP_BIN" -l "$APP_DIR/console.php" >/dev/null
log "语法检查通过"
SELF="$(curl -sk -o /dev/null -w '%{http_code}' -H "Host: ${DOMAIN}" https://127.0.0.1/ || true)"
log "本地 HTTPS 自检（HOST=${DOMAIN}）：HTTP ${SELF}"
case "$SELF" in
  200|302) log "部署完成 ✅  打开 https://${DOMAIN}/ 查看首页，https://${DOMAIN}/console.php?p=login 进入控制台";;
  *) warn "本地自检返回 ${SELF}，请查看 /www/server/nginx/logs/error.log";;
esac
echo
log "后续固定动作："
echo "  1) 若走了 install.php，装完立即删除 ${APP_DIR}/install.php"
echo "  2) 确认域名 ${DOMAIN} 已解析到本机（宝塔/云厂商处添加 A 记录）"
echo "  3) 宝塔面板 → 网站 → 设置 {$DOMAIN}：确认 SSL 证书与域名匹配、PHP 版本为 8.2"
