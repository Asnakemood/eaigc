# 运行时加固清单（上线前逐项执行）

## 1. PHP（php.ini / FPM）

**版本要求：PHP ≥ 8.2.35 / 8.3.36 / 8.4.27 / 8.5.12。**
2026 年 PHP 核心曝出 PHP2Shell（CVE-2026-109618 / CVE-2026-109619，CVSS 9.2，未授权 RCE，影响所有 SAPI，无法用 ini 缓解），8.1 及更早已 EOL。升级后必须 `systemctl restart php8.2-fpm`。

```ini
display_errors = Off
log_errors = On
expose_php = Off
allow_url_include = Off
allow_url_fopen = Off        ; 本项目外呼全部走 curl，可关闭
phar.readonly = On
open_basedir = /var/www/wenjian/:/tmp/
disable_functions = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,dl,putenv
; 本项目不依赖 putenv（.env 读入进程内数组），宝塔默认禁用 putenv 可直接运行
upload_max_filesize = 12M
post_max_size = 12M
max_execution_time = 60
session.save_path = /var/lib/php/sessions-wenjian   ; 独立目录，权限 0700，属主 FPM 用户
```

FPM 独立 pool（`/etc/php/8.2/fpm/pool.d/wenjian.conf`）：

```ini
[wenjian]
user = wenjian
group = wenjian
listen = /run/php/php8.2-fpm.sock     ; unix socket，不暴露 TCP 端口
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 20
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 6
php_admin_value[open_basedir] = /var/www/wenjian/:/tmp/
php_admin_flag[display_errors] = off
clear_env = no
```

## 2. MySQL 8.0.36

```sql
-- 最小权限业务账号：只给 DML，不给 DDL / FILE / SUPER
CREATE USER 'wenjian'@'127.0.0.1' IDENTIFIED BY '强随机密码';
GRANT SELECT, INSERT, UPDATE, DELETE ON wenjian.* TO 'wenjian'@'127.0.0.1';
FLUSH PRIVILEGES;
```

```ini
[mysqld]
local_infile = OFF
secure_file_priv = /var/lib/mysql-files
bind-address = 127.0.0.1
```

## 3. 目录权限

```bash
chown -R wenjian:wenjian /var/www/wenjian
chmod 600 /var/www/wenjian/.env
chmod -R 750 /var/www/wenjian/uploads /var/www/wenjian/logs
chmod 644 /var/www/wenjian/index.php
# 单文件部署：uploads/logs 在站点目录内，必须同时配置 Nginx deny（docs/nginx.conf.example）
# 程序首次运行会自动在 uploads/logs 写入 .htaccess（Apache 双保险）
```

## 4. 备份

- 每日 `mysqldump --single-transaction wenjian | gpg -c` 加密后异地存放。
- `uploads/tasks`、`uploads/avatars` 每日增量同步。
- 每季度做一次恢复演练。

## 5. 上线自检

```bash
find /var/www/wenjian -name '*.php' -exec php -l {} \;
python3 audit_php_security.py /var/www/wenjian --exclude vendor   # 技能自带审计脚本
composer audit   # 如后续引入依赖
```