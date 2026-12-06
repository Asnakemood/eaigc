<?php
declare(strict_types=1);

/**
 * ============================================================
 * 文鉴检测 / E-AIGC · 论文 AIGC 检测平台（单文件版）
 * ------------------------------------------------------------
 * 全部功能集中在本文件：安全底座、邮箱验证码注册登录、SMTP 发信、
 * 创建检测任务（上传/文本 + 极验 v3）、我的任务与报告、工单系统、
 * 个人设置、管理后台。通过 ?p=xxx 路由访问对应功能。
 *
 * 部署：本文件 + .env + schema.sql 放到站点目录，Web 根指向本目录，
 * 并按 docs/nginx.conf.example 禁止 uploads/logs/.env 被直接访问。
 * PHP >= 8.2.35（PHP2Shell 修复版本），MySQL 8.0.36+。
 * ============================================================
 */

define('BASE_PATH', __DIR__);

// 入口文件名自适应：index.php 可随意改名（如 console.php），全站链接自动跟随。
// CLI 下取 argv[0]；Web 下取 SCRIPT_NAME，白名单校验防注入。
(function (): void {
    $name = PHP_SAPI === 'cli'
        ? basename((string) ($GLOBALS['argv'][0] ?? 'index.php'))
        : basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    if (preg_match('/^[A-Za-z0-9_-]{1,64}\.php$/', $name) !== 1) {
        $name = 'index.php';
    }
    define('ENTRY', $name);
})();

// ---------------------------------------------------------------- 配置（.env）
// 不使用 putenv（宝塔等环境默认 disable_functions 含 putenv）：
// 配置存入进程内数组，env() 优先读数组，其次读真实环境变量（FPM env[] 注入仍可用）。
(function (): void {
    $vars = [];
    $file = BASE_PATH . '/.env';
    if (!is_file($file)) {
        http_response_code(500);
        exit('服务未配置：缺少 .env（运行 install.php 或参考 .env.example）');
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if ($k !== '' && !array_key_exists($k, $vars)) {
            $vars[$k] = $v;
        }
    }
    $GLOBALS['__ENV_VARS'] = $vars;
})();

function env(string $key, string $default = ''): string
{
    $vars = $GLOBALS['__ENV_VARS'] ?? [];
    if (array_key_exists($key, $vars)) {
        return $vars[$key];
    }
    $v = getenv($key);
    return $v === false ? $default : $v;
}

// ---------------------------------------------------------------- 运行时安全
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', BASE_PATH . '/logs/php-error.log');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');
mb_internal_encoding('UTF-8');

set_exception_handler(static function (Throwable $e): void {
    error_log('[uncaught] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo env('APP_DEBUG') === 'true' ? $e->getMessage() : '服务暂时不可用，请稍后再试';
    exit;
});

// ---------------------------------------------------------------- 存储目录与防护
// 单文件部署时存储目录位于站点目录内：自动写入 .htaccess 拒绝直接访问，
// Nginx 必须同时配置 deny 规则（见 docs/nginx.conf.example），双保险。
(function (): void {
    foreach (['uploads', 'uploads/tasks', 'uploads/tmp', 'uploads/avatars', 'uploads/reports', 'logs'] as $dir) {
        $path = BASE_PATH . '/' . $dir;
        if (!is_dir($path)) {
            @mkdir($path, 0750, true);
        }
        $ht = $path . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
        }
        $idx = $path . '/index.html';
        if (!is_file($idx)) {
            @file_put_contents($idx, '');
        }
    }
    // 根目录敏感文件防护（Apache；Nginx 用配置规则）
    $rootHt = BASE_PATH . '/.htaccess';
    if (!is_file($rootHt)) {
        @file_put_contents($rootHt, "<FilesMatch \"^\\.(env|git|htaccess)|\\.(sql|md|log)$\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n</FilesMatch>\n");
    }
})();


/**
 * 安全相关异常基类。业务层 catch 后统一转 400/403，不要把 message 回显给用户。
 */
class SecurityException extends \RuntimeException
{
}

class UploadException extends SecurityException
{
}

class CryptoException extends SecurityException
{
}



/**
 * 输出层：按上下文编码，杜绝 XSS。
 * 记住：转义只发生在输出时，不要「入库前转义」。
 */
final class Output
{
    private function __construct()
    {
    }

    /** HTML 文本 / 属性值（ENT_QUOTES 已覆盖单双引号） */
    public static function e(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            $value = '';
        }

        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** 放进 <script> 的数据（禁止用字符串拼 JS） */
    public static function js(mixed $value): string
    {
        $json = json_encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return $json === false ? 'null' : $json;
    }

    /** URL 参数 / 查询串 */
    public static function url(string $value): string
    {
        return rawurlencode($value);
    }

    /**
     * 用户可控链接：只放行 http/https 与站内相对路径，阻断 javascript:/data:/协议相对 //evil.com。
     */
    public static function link(mixed $value, string $fallback = '#'): string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '' || str_starts_with($url, '//') || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return $fallback;
        }
        if ($url[0] === '/' || $url[0] === '#') {
            return $url;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return $fallback;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return $fallback;
        }

        return $url;
    }

    /** 输出 JSON 并终止（API 统一出口） */
    public static function json(mixed $data, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo self::js($data);
        exit;
    }

    /**
     * 下载受控文件：$file 必须位于 $baseDir 内，防目录穿越。
     */
    public static function download(string $baseDir, string $relativePath, string $downloadName): void
    {
        $base = realpath($baseDir);
        $full = realpath($baseDir . '/' . ltrim($relativePath, '/'));
        if ($base === false || $full === false || !str_starts_with($full, $base . DIRECTORY_SEPARATOR)) {
            http_response_code(404);
            exit;
        }
        if (!is_file($full) || !is_readable($full)) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . rawurlencode($downloadName) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . (string) filesize($full));
        readfile($full);
        exit;
    }

    /** 安全响应头（CSP 建议另配 nonce，见 references/02-xss-csrf-output.md） */
    public static function securityHeaders(string $cspNonce = ''): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
        $scriptSrc = "'self'" . ($cspNonce !== '' ? " 'nonce-" . $cspNonce . "'" : '');
        header(
            "Content-Security-Policy: default-src 'self'; script-src " . $scriptSrc
            . "; object-src 'none'; base-uri 'self'; frame-ancestors 'none'"
        );
        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }

        return isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
            && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
    }
}



/**
 * 输入层：类型、长度、范围、枚举、格式五维校验。
 * 原则：只认白名单；数组/对象一律拒绝（防参数污染，如 id[]=1）。
 * 返回 null 表示不合法，由调用方统一报 400，不要静默用默认值兜底关键字段。
 */
final class Input
{
    private function __construct()
    {
    }

    public static function str(mixed $value, int $maxLength = 255, bool $trim = true): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        if ($trim) {
            $value = trim($value);
        }
        if ($maxLength > 0 && self::length($value) > $maxLength) {
            return null;
        }

        return $value;
    }

    public static function requiredStr(mixed $value, int $maxLength = 255): ?string
    {
        $v = self::str($value, $maxLength);

        return ($v === null || $v === '') ? null : $v;
    }

    public static function int(mixed $value, ?int $min = null, ?int $max = null): ?int
    {
        $n = filter_var($value, FILTER_VALIDATE_INT);
        if ($n === false || !is_int($n)) {
            return null;
        }
        if (($min !== null && $n < $min) || ($max !== null && $n > $max)) {
            return null;
        }

        return $n;
    }

    public static function id(mixed $value): ?int
    {
        return self::int($value, 1);
    }

    public static function bool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'true' || $value === 'on') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'false' || $value === 'off') {
            return false;
        }

        return null;
    }

    /** @param array<int,string> $allowed */
    public static function enum(mixed $value, array $allowed, ?string $default = null): ?string
    {
        $v = self::str($value, 64);

        return ($v !== null && in_array($v, $allowed, true)) ? $v : $default;
    }

    public static function email(mixed $value): ?string
    {
        $v = self::str($value, 254);
        if ($v === null || strpbrk($v, "\r\n") !== false) {
            return null;
        }

        return filter_var($v, FILTER_VALIDATE_EMAIL) === false ? null : $v;
    }

    /** 日期字符串：必须严格匹配格式，拒绝 2026-02-30 这类「能过 strtotime」的值 */
    public static function date(mixed $value, string $format = 'Y-m-d'): ?string
    {
        $v = self::str($value, 32);
        if ($v === null || $v === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!' . $format, $v);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($d === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $d->format($format);
    }

    /** @return array<int,int>|null */
    public static function intList(mixed $value, int $maxItems = 100): ?array
    {
        if (!is_array($value) || $value === [] || count($value) > $maxItems) {
            return null;
        }
        $out = [];
        foreach ($value as $item) {
            $n = self::id($item);
            if ($n === null) {
                return null;
            }
            $out[$n] = $n;
        }

        return array_values($out);
    }

    /** 长度用 mb 统计，避免多字节绕过（未装 mbstring 时退化为 strlen 并做上限保护） */
    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}



/**
 * 密码学：AES-256-GCM 字段加密、不可预测 token、定时安全比较。
 * 密钥来自环境变量/KMS，长度任意但至少 32 字节随机；不要写进仓库。
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    private function __construct()
    {
    }

    /** 输出 base64(iv | tag | ciphertext)，可直接存 VARCHAR(512) */
    public static function encrypt(string $plain, string $key): string
    {
        $iv = random_bytes(self::IV_LEN);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, self::deriveKey($key), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);
        if ($cipher === false || strlen($tag) !== self::TAG_LEN) {
            throw new CryptoException('加密失败');
        }

        return base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $payload, string $key): string
    {
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) <= self::IV_LEN + self::TAG_LEN) {
            throw new CryptoException('密文格式错误');
        }
        $iv = substr($raw, 0, self::IV_LEN);
        $tag = substr($raw, self::IV_LEN, self::TAG_LEN);
        $cipher = substr($raw, self::IV_LEN + self::TAG_LEN);
        $plain = openssl_decrypt($cipher, self::CIPHER, self::deriveKey($key), OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new CryptoException('解密失败或数据被篡改');
        }

        return $plain;
    }

    /** URL 安全的随机 token（用于重置密码、邮箱验证、API Key） */
    public static function token(int $bytes = 32): string
    {
        if ($bytes < 16) {
            throw new SecurityException('token 长度至少 16 字节');
        }

        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** 定时安全比较，用于签名、token、HMAC 校验 */
    public static function equals(string $known, string $userSupplied): bool
    {
        return hash_equals($known, $userSupplied);
    }

    /** HMAC 签名（支付回调、内部 API） */
    public static function sign(string $data, string $secret): string
    {
        return hash_hmac('sha256', $data, $secret);
    }

    public static function verifySignature(string $data, string $signature, string $secret): bool
    {
        return hash_equals(self::sign($data, $secret), $signature);
    }

    private static function deriveKey(string $key): string
    {
        // 任意长度密钥 → 固定 32 字节；同一密钥必须稳定
        return hash('sha256', $key, true);
    }
}




/**
 * 数据访问层：强制真预处理 + 类型绑定。
 * 禁止在业务代码里拼 SQL 字符串；表名/排序/分页只能走白名单映射。
 */
final class Db
{
    private static ?PDO $pdo = null;

    private function __construct()
    {
    }

    /**
     * MySQL 必传 ATTR_EMULATE_PREPARES=false（真预处理）；SQLite 测试环境自动跳过。
     *
     * @param array{dsn:string,user?:?string,pass?:?string,options?:array<int,mixed>} $config
     */
    public static function connect(array $config): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ];
        $isMysql = str_starts_with($config['dsn'], 'mysql:');
        if ($isMysql) {
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
        }
        foreach (($config['options'] ?? []) as $key => $value) {
            $options[$key] = $value;
        }

        $pdo = new PDO($config['dsn'], $config['user'] ?? null, $config['pass'] ?? null, $options);
        if ($isMysql) {
            $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        }
        self::$pdo = $pdo;

        return $pdo;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            throw new SecurityException('数据库未初始化，先调用 Db::connect()');
        }

        return self::$pdo;
    }

    /**
     * @param array<int|string,mixed> $params 命名参数（'id' 或 ':id'）或位置参数（0 起）
     */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        self::bind($stmt, $params);
        $stmt->execute();

        return $stmt;
    }

    /** @param array<int|string,mixed> $params */
    public static function select(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** @param array<int|string,mixed> $params */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<int|string,mixed> $params */
    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();

        return $v === false ? null : $v;
    }

    /** @param array<int|string,mixed> $params */
    public static function insert(string $sql, array $params = []): int
    {
        self::run($sql, $params);

        return (int) self::pdo()->lastInsertId();
    }

    /** @param array<int|string,mixed> $params */
    public static function affected(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /**
     * 事务包裹：异常自动回滚。所有「扣库存 + 建订单」类操作必须放这里。
     *
     * @template T
     * @param callable(PDO):T $fn
     * @return T
     */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn($pdo);
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * 排序列白名单。$map 形如 ['created_at' => 'created_at', 'price' => 'price']，
     * 值必须是代码里写死的真实列名，绝不能用用户输入当列名。
     *
     * @param array<string,string> $map
     */
    public static function sortColumn(string $input, array $map, string $fallback = 'id'): string
    {
        return $map[$input] ?? $fallback;
    }

    public static function direction(string $input): string
    {
        return strtoupper($input) === 'ASC' ? 'ASC' : 'DESC';
    }

    /** LIMIT 只接受 1..$max 的整数；超上限夹到 $max，非法值回落默认 */
    public static function limit(mixed $input, int $default = 20, int $max = 100): int
    {
        $n = filter_var($input, FILTER_VALIDATE_INT);
        if (!is_int($n) || $n < 1) {
            return $default;
        }

        return $n > $max ? $max : $n;
    }

    /**
     * IN 查询占位符生成，替代 implode(',', $ids)。
     *
     * @param array<int,int|string> $values
     * @return array{0:string,1:array<string,int|string>} [占位符片段, 参数字典]
     */
    public static function inClause(array $values, string $prefix = 'in'): array
    {
        $values = array_values(array_unique($values));
        if ($values === []) {
            return ['(NULL)', []]; // id IN (NULL) 恒不命中，安全兜底
        }
        $placeholders = [];
        $params = [];
        foreach ($values as $i => $value) {
            $key = ':' . $prefix . $i;
            $placeholders[] = $key;
            $params[$key] = $value;
        }

        return ['(' . implode(', ', $placeholders) . ')', $params];
    }

    /** @param array<int|string,mixed> $params */
    private static function bind(PDOStatement $stmt, array $params): void
    {
        if ($params === []) {
            return;
        }
        $hasInt = false;
        $hasStr = false;
        foreach (array_keys($params) as $key) {
            if (is_int($key)) {
                $hasInt = true;
            } else {
                $hasStr = true;
            }
        }
        if ($hasInt && $hasStr) {
            throw new SecurityException('参数数组不能混用位置下标与命名占位符');
        }

        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with((string) $key, ':') ? $key : ':' . $key);
            $stmt->bindValue($name, $value, self::typeOf($value));
        }
    }

    private static function typeOf(mixed $value): int
    {
        return match (true) {
            is_int($value)  => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default         => PDO::PARAM_STR,
        };
    }
}




/**
 * 登录/接口限频。表结构：
 * CREATE TABLE login_attempts (
 *   id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 *   scope VARCHAR(32) NOT NULL,
 *   identifier VARCHAR(128) NOT NULL,
 *   ip VARCHAR(45) NOT NULL,
 *   created_at DATETIME NOT NULL,
 *   KEY idx_scope_ident (scope, identifier, created_at),
 *   KEY idx_ip (ip, created_at)
 * ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
 */
final class Throttle
{
    private string $table;

    public function __construct(private PDO $pdo, string $table = 'login_attempts')
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new SecurityException('限频表名非法');
        }
        $this->table = $table;
    }

    public function record(string $scope, string $identifier, string $ip): void
    {
        $sql = "INSERT INTO {$this->table} (scope, identifier, ip, created_at) VALUES (:scope, :identifier, :ip, :created_at)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':scope'      => $scope,
            ':identifier' => $identifier,
            ':ip'         => $ip,
            ':created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 超过阈值返回 true（此时应拒绝登录并要求验证码或锁定） */
    public function isBlocked(
        string $scope,
        string $identifier,
        string $ip,
        int $maxPerIdentifier = 5,
        int $maxPerIp = 20,
        int $window = 900
    ): bool {
        $since = date('Y-m-d H:i:s', time() - $window);
        $sql = "SELECT
                    SUM(CASE WHEN scope = :scope1 AND identifier = :ident THEN 1 ELSE 0 END) AS by_id,
                    SUM(CASE WHEN ip = :ip1 THEN 1 ELSE 0 END) AS by_ip
                FROM {$this->table}
                WHERE created_at >= :since";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':scope1' => $scope,
            ':ident'  => $identifier,
            ':ip1'    => $ip,
            ':since'  => $since,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }

        return ((int) $row['by_id']) >= $maxPerIdentifier || ((int) $row['by_ip']) >= $maxPerIp;
    }

    /** 登录成功后清空该账号的失败记录 */
    public function clear(string $scope, string $identifier): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM {$this->table} WHERE scope = :scope AND identifier = :ident");
        $stmt->execute([':scope' => $scope, ':ident' => $identifier]);
    }

    public function cleanup(int $olderThanSeconds = 86400): int
    {
        $stmt = $this->pdo->prepare("DELETE FROM {$this->table} WHERE created_at < :before");
        $stmt->execute([':before' => date('Y-m-d H:i:s', time() - $olderThanSeconds)]);

        return $stmt->rowCount();
    }
}




/**
 * 授权：越权（IDOR）是商业站第一高发问题。
 * 规则：任何按 id 取资源的地方，SQL 里必须同时带属主条件，不要「先查出来再判断」。
 */
final class Access
{
    private const IDENT_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    private function __construct()
    {
    }

    /**
     * 归属校验：返回 true 表示该资源确实属于该用户。
     * 表名/列名只能是代码常量，禁止来自请求参数。
     */
    public static function owns(
        PDO $pdo,
        string $table,
        int $id,
        int $ownerId,
        string $ownerColumn = 'user_id'
    ): bool {
        if (preg_match(self::IDENT_PATTERN, $table) !== 1 || preg_match(self::IDENT_PATTERN, $ownerColumn) !== 1) {
            throw new SecurityException('非法的表名或列名');
        }
        $sql = "SELECT COUNT(*) FROM {$table} WHERE id = :id AND {$ownerColumn} = :owner";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $id, ':owner' => $ownerId]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** 条件不成立即 403 终止 */
    public static function allow(bool $condition): void
    {
        if (!$condition) {
            self::deny();
        }
    }

    public static function deny(): never
    {
        http_response_code(403);
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (str_contains((string) $accept, 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"code":403,"message":"无权访问"}';
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Forbidden';
        }
        exit;
    }

    /**
     * 角色检查（RBAC）。角色集合来自服务端用户表，绝不能来自前端传参。
     *
     * @param array<int,string> $userRoles
     */
    public static function hasRole(array $userRoles, string $required): bool
    {
        return in_array($required, $userRoles, true);
    }
}



/**
 * 认证与会话：密码哈希、安全会话、登录态读写、角色校验。
 * 会话落盘建议 Redis；本类只负责「参数安全」，存储由 session.save_path 决定。
 */
final class Auth
{
    private const UID_KEY = 'uid';
    private const LOGIN_AT = 'login_at';
    private const LAST_ACT = 'last_activity';

    private function __construct()
    {
    }

    // ------------------------------------------------------------------ 密码

    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $options = $algo === PASSWORD_BCRYPT ? ['cost' => 12] : [];
        $hash = password_hash($password, $algo, $options);
        if (!is_string($hash) || $hash === '') {
            throw new SecurityException('password_hash 失败');
        }

        return $hash;
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return $hash !== '' && password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;

        return password_needs_rehash($hash, $algo, $algo === PASSWORD_BCRYPT ? ['cost' => 12] : []);
    }

    // ------------------------------------------------------------------ 会话

    /**
     * @param array<string,string> $overrides 覆盖 ini 项，如 ['session.gc_maxlifetime' => '1800']
     */
    public static function startSession(array $overrides = []): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = Output::isHttps();
        $ini = [
            'session.use_strict_mode'        => '1',
            'session.use_only_cookies'       => '1',
            'session.use_trans_sid'          => '0',
            'session.cookie_httponly'        => '1',
            'session.cookie_secure'          => $https ? '1' : '0',
            'session.cookie_samesite'        => 'Lax',
            'session.sid_length'             => '48',
            'session.sid_bits_per_character' => '5',
            'session.gc_maxlifetime'         => '604800',
        ];
        foreach ($overrides as $key => $value) {
            $ini[$key] = $value;
        }
        foreach ($ini as $key => $value) {
            @ini_set($key, (string) $value);
        }
        session_set_cookie_params([
            'lifetime' => 604800,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    /** 登录成功后调用：换 ID + 写登录态 */
    public static function login(int|string $userId, bool $bindUserAgent = false): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION[self::UID_KEY] = is_int($userId) ? $userId : (int) $userId;
        $_SESSION[self::LOGIN_AT] = time();
        $_SESSION[self::LAST_ACT] = time();
        if ($bindUserAgent) {
            $_SESSION['ua_hash'] = self::userAgentHash();
        }
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies') !== '0') {
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => '/',
                'secure'   => Output::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_destroy();
    }

    public static function userId(): ?int
    {
        self::startSession();
        $uid = $_SESSION[self::UID_KEY] ?? null;
        if (!is_int($uid) || $uid <= 0) {
            return null;
        }

        return $uid;
    }

    /** 空闲超时：默认 30 分钟，超时自动登出 */
    public static function checkIdle(int $idleSeconds = 1800): void
    {
        if (self::userId() === null) {
            return;
        }
        $last = $_SESSION[self::LAST_ACT] ?? 0;
        if (!is_int($last) || (time() - $last) > $idleSeconds) {
            self::logout();
            return;
        }
        $_SESSION[self::LAST_ACT] = time();
    }

    public static function requireLogin(string $loginUrl = '/login'): int
    {
        $uid = self::userId();
        if ($uid !== null) {
            return $uid;
        }
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (str_contains((string) $accept, 'application/json')) {
            Output::json(['code' => 401, 'message' => '未登录'], 401);
        }
        if (!headers_sent()) {
            header('Location: ' . $loginUrl, true, 302);
        }
        exit;
    }

    /**
     * @param array<int,string> $roles 当前用户拥有的角色
     */
    public static function requireRole(string $required, array $roles, string $loginUrl = '/login'): int
    {
        $uid = self::requireLogin($loginUrl);
        if (!in_array($required, $roles, true)) {
            http_response_code(403);
            $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
            if (str_contains((string) $accept, 'application/json')) {
                Output::json(['code' => 403, 'message' => '无权访问'], 403);
            }
            echo 'Forbidden';
            exit;
        }

        return $uid;
    }

    private static function userAgentHash(): string
    {
        return hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }
}



/**
 * CSRF：状态变更请求必须校验 token。
 * 用法：表单里 Output::raw(Csrf::field()) 输出；控制器顶部 Csrf::requireValid($_POST['_csrf'] ?? null)。
 */
final class Csrf
{
    private const SESSION_KEY = '_csrf_token';
    private const FIELD = '_csrf';

    private function __construct()
    {
    }

    public static function token(): string
    {
        Auth::startSession();
        if (!isset($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])
            || strlen($_SESSION[self::SESSION_KEY]) < 32
        ) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    public static function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . Output::e(self::token()) . '">';
    }

    /**
     * @param bool $rotate 一次性 token（支付、改密等关键操作传 true）
     */
    public static function check(mixed $token, bool $rotate = false): bool
    {
        Auth::startSession();
        $expected = $_SESSION[self::SESSION_KEY] ?? '';
        if (!is_string($expected) || $expected === '' || !is_string($token) || $token === '') {
            return false;
        }
        $ok = hash_equals($expected, $token);
        if ($ok && $rotate) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $ok;
    }

    /**
     * Origin/Referer 二次校验（不能单靠它，只作纵深）。
     */
    public static function checkOrigin(string $expectedHost, ?string $origin = null, ?string $referer = null): bool
    {
        $source = $origin ?? $referer;
        if ($source === null || $source === '') {
            return false;
        }
        $host = parse_url($source, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }

        return hash_equals(strtolower($expectedHost), strtolower($host));
    }

    /** 校验失败直接 403 终止（写操作控制器的第一行） */
    public static function requireValid(mixed $token, bool $rotate = false): void
    {
        if (!self::check($token, $rotate)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Invalid CSRF token';
            exit;
        }
    }
}



/**
 * 上传：五重校验（扩展名 → 真实 MIME → 魔数 → 图片结构 → 重编码）+ 随机文件名。
 * 目录层防护（禁止执行）必须同时在 Nginx/Apache 配置，见 references/04-file-and-exec.md。
 */
final class Upload
{
    private const MAX_PIXELS = 40_000_000;

    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** 只登记需要支持的类型；未登记的类型一律拒绝 */
    private const MIME_MAP = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf'  => ['application/pdf'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'doc'  => ['application/msword', 'application/vnd.ms-word', 'application/x-msword'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'csv'  => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
        'txt'  => ['text/plain'],
    ];

    private function __construct()
    {
    }

    /**
     * 处理 $_FILES 中的单个文件。
     *
     * @param array{tmp_name?:mixed,name?:mixed,size?:mixed,error?:mixed} $file
     * @param array<int,string> $allowedExt
     * @return array{path:string,name:string}
     */
    public static function store(array $file, string $destDir, array $allowedExt, int $maxBytes = 5_242_880): array
    {
        if (!isset($file['tmp_name'], $file['name'], $file['error'], $file['size'])
            || !is_string($file['tmp_name']) || !is_string($file['name'])
        ) {
            throw new UploadException('上传参数不完整');
        }
        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            throw new UploadException('上传失败，错误码：' . (int) $file['error']);
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            throw new UploadException('非法的上传来源');
        }
        $newName = self::validate($file['tmp_name'], $file['name'], (int) $file['size'], $allowedExt, $maxBytes);
        $dir = self::ensureDir($destDir);
        $final = $dir . '/' . $newName;

        if (in_array(self::extOf($newName), self::IMAGE_EXT, true)) {
            self::reencode($file['tmp_name'], $final, self::extOf($newName));
        } elseif (!move_uploaded_file($file['tmp_name'], $final)) {
            throw new UploadException('文件落盘失败');
        }
        @chmod($final, 0644);

        return ['path' => $final, 'name' => $newName];
    }

    /**
     * 非 HTTP 场景（CLI 导入、队列消费、测试）使用；校验规则与 store() 完全一致。
     *
     * @param array<int,string> $allowedExt
     * @return array{path:string,name:string}
     */
    public static function storePath(
        string $sourcePath,
        string $originalName,
        string $destDir,
        array $allowedExt,
        int $maxBytes = 5_242_880
    ): array {
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new UploadException('源文件不可读');
        }
        $size = (int) filesize($sourcePath);
        $newName = self::validate($sourcePath, $originalName, $size, $allowedExt, $maxBytes);
        $dir = self::ensureDir($destDir);
        $final = $dir . '/' . $newName;
        if (in_array(self::extOf($newName), self::IMAGE_EXT, true)) {
            self::reencode($sourcePath, $final, self::extOf($newName));
        } elseif (!copy($sourcePath, $final)) {
            throw new UploadException('文件复制失败');
        }
        @chmod($final, 0644);

        return ['path' => $final, 'name' => $newName];
    }

    /** 上传目录不应位于可执行 Web 根目录内 */
    public static function assertOutsideWebRoot(string $destDir, string $webRoot): void
    {
        $root = realpath($webRoot);
        $dir = realpath($destDir);
        if ($root === false || $dir === false) {
            throw new UploadException('目录不存在');
        }
        if ($dir === $root || str_starts_with($dir, $root . DIRECTORY_SEPARATOR)) {
            throw new UploadException('上传目录位于 Web 根目录内，必须改为非执行目录或对象存储');
        }
    }

    // ------------------------------------------------------------------ 内部

    /** @param array<int,string> $allowedExt */
    private static function validate(string $path, string $originalName, int $size, array $allowedExt, int $maxBytes): string
    {
        $allowed = array_values(array_unique(array_map('strtolower', $allowedExt)));
        if ($allowed === []) {
            throw new UploadException('未配置允许的扩展名');
        }
        $actual = @filesize($path);
        if ($size <= 0 || $size > $maxBytes || $actual === false || $actual <= 0 || $actual > $maxBytes) {
            throw new UploadException('文件大小超出限制');
        }
        $ext = self::extOf($originalName);
        if ($ext === '' || !in_array($ext, $allowed, true)) {
            throw new UploadException('文件类型不允许（当前仅支持 docx / doc / txt）');
        }
        if (!isset(self::MIME_MAP[$ext])) {
            throw new UploadException('未登记的文件类型');
        }
        // 有些工具把 docx 存成 .doc：按真实文件头纠正扩展名
        $head = (string) file_get_contents($path, false, null, 0, 32);
        if ($ext === 'doc' && str_starts_with($head, "PK\x03\x04")) {
            $ext = 'docx';
        }
        self::assertType($path, $ext);
        if (in_array($ext, self::IMAGE_EXT, true)) {
            self::assertImage($path);
        }

        return bin2hex(random_bytes(16)) . '.' . $ext;
    }

    /**
     * 类型校验：以文件头/包结构为准，finfo 只作为辅助。
     * 原因：Ubuntu 24 的 libmagic 5.45 对 Word 97-2003 会返回 application/x-ole-storage，
     * 对部分 docx 返回 application/octet-stream，单看 MIME 会把正常文档判成“类型不符”。
     */
    private static function assertType(string $path, string $ext): void
    {
        $head = (string) file_get_contents($path, false, null, 0, 32);
        if ($ext === 'docx') {
            if (!str_starts_with($head, "PK\x03\x04")) {
                throw new UploadException('docx 文件头不符，可能不是有效的 Word 文档');
            }
            self::assertZipEntry($path, 'word/document.xml', 'docx 缺少正文结构，可能已损坏');
            return;
        }
        if ($ext === 'doc') {
            // Word 97-2003 为 OLE2 复合文档；部分导出工具会把 RTF 存成 .doc
            if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
                return;
            }
            if (preg_match('/^\s*\{\\\\rtf/i', $head) === 1) {
                return;
            }
            throw new UploadException('doc 文件头不符，请在 Word/WPS 中另存为 docx 后重试');
        }
        if ($ext === 'txt') {
            self::assertPlainText($path);
            return;
        }
        if (!in_array(self::mime($path), self::MIME_MAP[$ext], true)) {
            throw new UploadException('文件真实类型与扩展名不符');
        }
        self::assertMagic($path, $ext);
    }

    private static function assertZipEntry(string $path, string $entry, string $message): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new UploadException($message);
        }
        $found = $zip->locateName($entry) !== false;
        $zip->close();
        if (!$found) {
            throw new UploadException($message);
        }
    }

    private static function assertPlainText(string $path): void
    {
        $content = (string) file_get_contents($path);
        if ($content === '') {
            throw new UploadException('文本内容为空');
        }
        if (str_contains($content, "\0")) {
            throw new UploadException('文本文件含二进制内容，请另存为 UTF-8 纯文本');
        }
        if (str_contains($content, '<?') || str_contains($content, '<%')) {
            throw new UploadException('文本文件含可执行标记，已拒绝');
        }
        if (!mb_check_encoding($content, 'UTF-8') && !mb_check_encoding($content, 'GB18030')) {
            throw new UploadException('文本编码无法识别，请另存为 UTF-8');
        }
    }

    private static function mime(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);

        return is_string($mime) ? strtolower($mime) : '';
    }

    private static function assertMagic(string $path, string $ext): void
    {
        $head = (string) file_get_contents($path, false, null, 0, 16);
        $expected = match ($ext) {
            'pdf'                        => str_starts_with($head, '%PDF-'),
            'zip', 'docx', 'xlsx'        => str_starts_with($head, "PK\x03\x04"),
            'doc'                        => str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
            default                      => true,
        };
        if (!$expected) {
            throw new UploadException('文件头与类型不符');
        }
        if (in_array($ext, ['csv', 'txt'], true)) {
            $content = (string) file_get_contents($path);
            if (str_contains($content, '<?') || str_contains($content, '<%')) {
                throw new UploadException('文本文件含可执行标记，已拒绝');
            }
        }
    }

    private static function assertImage(string $path): void
    {
        $info = @getimagesize($path);
        if (!is_array($info)) {
            throw new UploadException('图片无法解析');
        }
        [$width, $height, $type] = $info;
        if ($width <= 0 || $height <= 0 || ($width * $height) > self::MAX_PIXELS) {
            throw new UploadException('图片尺寸非法或过大');
        }
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new UploadException('不支持的图片格式');
        }
    }

    /** 重编码：剥离 EXIF、尾部附加数据与图片马 */
    private static function reencode(string $src, string $dst, string $ext): void
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new UploadException('缺少 GD 扩展，无法安全处理图片');
        }
        $data = file_get_contents($src);
        if ($data === false) {
            throw new UploadException('读取图片失败');
        }
        $img = @imagecreatefromstring($data);
        if ($img === false) {
            throw new UploadException('图片解码失败');
        }
        if (in_array($ext, ['png', 'webp'], true)) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }
        $ok = match ($ext) {
            'jpg', 'jpeg' => imagejpeg($img, $dst, 85),
            'png'         => imagepng($img, $dst, 6),
            'gif'         => imagegif($img, $dst),
            'webp'        => function_exists('imagewebp') ? imagewebp($img, $dst, 85) : false,
            default       => false,
        };
        imagedestroy($img);
        if ($ok !== true) {
            throw new UploadException('图片重编码失败');
        }
    }

    /** 头像方形归一化：居中裁正方形并缩放到指定边长（默认 512），保证前端裁剪结果与库中文件一致 */
    public static function avatarSquare(string $path, int $size = 512): void
    {
        if (!function_exists('imagecreatefromstring') || !is_file($path)) {
            return;
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            return;
        }
        $img = @imagecreatefromstring($data);
        if ($img === false) {
            return;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $side = min($w, $h);
        $sx = (int) (($w - $side) / 2);
        $sy = (int) (($h - $side) / 2);
        $dst = imagecreatetruecolor($size, $size);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $trans = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $size, $size, $trans);
        imagecopyresampled($dst, $img, 0, 0, $sx, $sy, $size, $size, $side, $side);
        imagedestroy($img);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $ok = match ($ext) {
            'jpg', 'jpeg' => imagejpeg($dst, $path, 90),
            'png'         => imagepng($dst, $path, 7),
            'webp'        => function_exists('imagewebp') ? imagewebp($dst, $path, 90) : false,
            default       => false,
        };
        imagedestroy($dst);
        if ($ok !== true) {
            throw new UploadException('头像方正化处理失败');
        }
    }

    private static function ensureDir(string $destDir): string
    {
        $dir = rtrim($destDir, '/\\');
        if ($dir === '') {
            throw new UploadException('上传目录未配置');
        }
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new UploadException('上传目录创建失败');
        }
        if (!is_writable($dir)) {
            throw new UploadException('上传目录不可写');
        }
        $real = realpath($dir);

        return $real === false ? $dir : $real;
    }

    private static function extOf(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }
}



/**
 * 极简 SMTP 客户端（SSL 直连 465，AUTH LOGIN）。
 * 仅用于发送验证码等事务邮件；不依赖 Composer。
 * 凭证来自 .env，绝不写入日志。
 */
final class Mailer
{
    public static function send(string $to, string $subject, string $htmlBody): bool
    {
        $host = env('SMTP_HOST', 'smtp.qq.com');
        $port = (int) env('SMTP_PORT', '465');
        $user = env('SMTP_USER');
        $pass = env('SMTP_PASS');
        $fromName = env('SMTP_FROM_NAME', env('APP_NAME', '文鉴检测'));

        if ($user === '' || $pass === '') {
            error_log('[mailer] SMTP 未配置');
            return false;
        }

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client(
            'ssl://' . $host . ':' . $port,
            $errno,
            $errstr,
            10,
            STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]])
        );
        if ($fp === false) {
            error_log('[mailer] connect failed: ' . $errstr);
            return false;
        }
        stream_set_timeout($fp, 15);

        try {
            self::expect($fp, ['220']);
            self::cmd($fp, 'EHLO wenjian.local', ['250']);
            self::cmd($fp, 'AUTH LOGIN', ['334']);
            self::cmd($fp, base64_encode($user), ['334']);
            self::cmd($fp, base64_encode($pass), ['235']);
            self::cmd($fp, 'MAIL FROM:<' . $user . '>', ['250']);
            self::cmd($fp, 'RCPT TO:<' . $to . '>', ['250', '251']);
            self::cmd($fp, 'DATA', ['354']);

            $headers = [
                'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $user . '>',
                'To: <' . $to . '>',
                'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
                'Date: ' . date('r'),
                'Message-ID: <' . bin2hex(random_bytes(16)) . '@wenjian.local>',
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];
            $body = chunk_split(base64_encode($htmlBody));
            // 透明性处理：行首 "." 需双写
            $body = preg_replace('/^\./m', '..', $body) ?? $body;
            fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.\r\n");
            self::expect($fp, ['250']);
            fwrite($fp, "QUIT\r\n");
            fclose($fp);
            return true;
        } catch (\Throwable $e) {
            error_log('[mailer] ' . $e->getMessage()); // 只记协议错误，不含凭证
            if (is_resource($fp)) {
                fclose($fp);
            }
            return false;
        }
    }

    /** @param array<int,string> $codes */
    private static function cmd($fp, string $cmd, array $codes): void
    {
        fwrite($fp, $cmd . "\r\n");
        self::expect($fp, $codes);
    }

    /** @param array<int,string> $codes */
    private static function expect($fp, array $codes): void
    {
        $line = '';
        while (($row = fgets($fp, 515)) !== false) {
            $line .= $row;
            // 多行响应：第 4 字符为 "-" 表示还有后续
            if (strlen($row) >= 4 && $row[3] === ' ') {
                break;
            }
        }
        $code = substr($line, 0, 3);
        if (!in_array($code, $codes, true)) {
            // 响应可能含邮箱地址，脱敏后再记
            throw new \RuntimeException('SMTP 非预期响应 ' . $code);
        }
    }
}



/**
 * 邮箱验证码：域名白名单 → 限频 → 生成 → HMAC 存储 → SMTP 发送 → 定时安全校验。
 */
final class EmailCode
{
    /** 允许注册的邮箱后缀（精确匹配） */
    private const ALLOWED_DOMAINS = [
        'qq.com', '163.com', '126.com', 'yeah.net', 'sina.com', 'sina.cn',
        'sohu.com', 'outlook.com', 'hotmail.com', 'gmail.com', 'aliyun.com',
        '139.com', '189.cn', 'wo.com.cn',
    ];

    public const MAX_CHARS_NOTE = '验证码 10 分钟内有效';

    /** 白名单：固定后缀 + 任意 *.edu.cn */
    public static function domainAllowed(string $email): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $domain = strtolower(substr($email, $at + 1));
        if (in_array($domain, self::ALLOWED_DOMAINS, true)) {
            return true;
        }
        // *.edu.cn：edu.cn 前必须至少有一级有效标签
        if (str_ends_with($domain, '.edu.cn')) {
            $sub = substr($domain, 0, -7);
            return $sub !== '' && preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $sub) === 1;
        }
        return false;
    }

    /**
     * 发送验证码。返回 [ok, message]。
     * purpose: login（注册/登录）| delete（注销确认）
     */
    public static function send(string $email, string $purpose, string $ip): array
    {
        $email = Input::email($email) ?? '';
        if ($email === '' || !self::domainAllowed($email)) {
            return [false, '该邮箱后缀不支持注册，请使用常用邮箱或教育邮箱'];
        }
        $throttle = new Throttle(Db::pdo());
        // 发信限频：单邮箱 15 分钟 5 封 / 单 IP 15 分钟 20 封
        if ($throttle->isBlocked('code_send', $email, $ip, 5, 20, 900)) {
            return [false, '发送过于频繁，请 15 分钟后再试'];
        }
        // 60 秒重发间隔
        $last = Db::value(
            'SELECT created_at FROM email_codes WHERE email = :e AND purpose = :p ORDER BY id DESC LIMIT 1',
            ['e' => $email, 'p' => $purpose]
        );
        if (is_string($last) && (time() - strtotime($last)) < 60) {
            return [false, '请稍等 60 秒后再重新发送'];
        }

        $code = (string) random_int(100000, 999999);
        $hash = hash_hmac('sha256', $email . '|' . $purpose . '|' . $code, env('APP_KEY'));

        Db::run(
            'INSERT INTO email_codes (email, purpose, code_hash, expires_at, created_at) VALUES (:e, :p, :h, :exp, :now)',
            ['e' => $email, 'p' => $purpose, 'h' => $hash, 'exp' => date('Y-m-d H:i:s', time() + 600), 'now' => date('Y-m-d H:i:s')]
        );
        $throttle->record('code_send', $email, $ip);

        $appName = env('APP_NAME', '文鉴检测');
        $html = '<div style="max-width:520px;margin:0 auto;font-family:sans-serif;color:#1f1f1f">'
            . '<h2 style="font-weight:500">' . htmlspecialchars($appName, ENT_QUOTES) . '</h2>'
            . '<p>您的验证码是：</p>'
            . '<p style="font-size:32px;font-weight:600;letter-spacing:6px;color:#0b57d0">' . $code . '</p>'
            . '<p style="color:#444746;font-size:13px">10 分钟内有效。若非本人操作请忽略本邮件，切勿将验证码告知他人。</p></div>';
        $ok = Mailer::send($email, $appName . ' 邮箱验证码', $html);
        if (!$ok) {
            return [false, '验证码发送失败，请稍后重试'];
        }
        return [true, '验证码已发送，10 分钟内有效'];
    }

    /** 校验验证码：一次性、限时、限次、定时安全比较 */
    public static function verify(string $email, string $purpose, string $code, string $ip): bool
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }
        $throttle = new Throttle(Db::pdo());
        if ($throttle->isBlocked('code_verify', $email, $ip, 8, 30, 900)) {
            return false;
        }
        $row = Db::one(
            'SELECT id, code_hash, attempts FROM email_codes WHERE email = :e AND purpose = :p AND used = 0 AND expires_at > :now ORDER BY id DESC LIMIT 1',
            ['e' => $email, 'p' => $purpose, 'now' => date('Y-m-d H:i:s')]
        );
        if ($row === null) {
            $throttle->record('code_verify', $email, $ip);
            return false;
        }
        if ((int) $row['attempts'] >= 5) {
            return false;
        }
        Db::run('UPDATE email_codes SET attempts = attempts + 1 WHERE id = :id', ['id' => (int) $row['id']]);
        $expect = hash_hmac('sha256', $email . '|' . $purpose . '|' . $code, env('APP_KEY'));
        if (!hash_equals((string) $row['code_hash'], $expect)) {
            $throttle->record('code_verify', $email, $ip);
            return false;
        }
        // 一次性：本条及同邮箱同用途更早的全部作废
        Db::run('UPDATE email_codes SET used = 1 WHERE email = :e AND purpose = :p AND used = 0', ['e' => $email, 'p' => $purpose]);
        $throttle->clear('code_verify', $email);
        return true;
    }
}


/**
 * 极验行为验证 3.0 服务端（协议与官方 gt3-php-sdk 一致，HTTPS + 随机数加固）。
 * 用法：
 *   $init = Geetest::register();            // 页面渲染时调用，结果 JSON 交给前端 initGeetest
 *   $_SESSION['gt_challenge'] = $init['challenge'];
 *   $_SESSION['gt_status']    = $init['success'];
 *   $ok = Geetest::validate($challenge, $validate, $seccode);  // 提交时二次验证
 */
final class Geetest
{
    private const API = 'https://api.geetest.com';

    /** @return array{success:int,gt:string,challenge:string,new_captcha:int} */
    public static function register(): array
    {
        $gt = env('GEETEST_ID');
        $key = env('GEETEST_KEY');
        $url = self::API . '/register.php?' . http_build_query(['gt' => $gt, 'new_captcha' => 1, 'json_format' => 1]);
        $resp = self::httpGet($url);
        $challenge = '';
        if (is_string($resp)) {
            $obj = json_decode($resp, true);
            if (is_array($obj) && isset($obj['challenge']) && is_string($obj['challenge'])) {
                $challenge = $obj['challenge'];
            } elseif (preg_match('/^[0-9a-f]{32}$/', trim($resp)) === 1) {
                $challenge = trim($resp);
            }
        }
        if (strlen($challenge) === 32) {
            // raw 备用：部分接入场景 validate.php 认原始 challenge，校验失败时会用它重试一次
            return ['success' => 1, 'gt' => $gt, 'challenge' => md5($challenge . $key), 'raw' => $challenge, 'new_captcha' => 1];
        }
        // 宕机模式：本地生成 challenge（random_bytes 替代官方 demo 的 rand）
        $rnd1 = md5(bin2hex(random_bytes(8)));
        $rnd2 = md5(bin2hex(random_bytes(8)));
        return ['success' => 0, 'gt' => $gt, 'challenge' => $rnd1 . substr($rnd2, 0, 2), 'new_captcha' => 1];
    }

    /** 记录本次下发的 challenge（极验可能在交互中刷新 challenge，保留最近 5 个用于绑定校验） */
    public static function remember(array $init): void
    {
        $_SESSION['gt_challenge'] = (string) $init['challenge'];
        $_SESSION['gt_status'] = (int) $init['success'];
        $_SESSION['gt_raw'] = (string) ($init['raw'] ?? '');
        $list = $_SESSION['gt_challenges'] ?? [];
        if (!is_array($list)) {
            $list = [];
        }
        $list[] = (string) $init['challenge'];
        $_SESSION['gt_challenges'] = array_slice(array_values(array_unique($list)), -5);
    }

    /**
     * 极验 v3 在线校验：服务端只做两件事——
     * 1) 绑定本次会话下发过的 challenge（防换站重放）；2) 调 validate.php 校验 seccode。
     * 注意：gt3 官方协议不再做 md5(key.'geetest'.challenge) 比对，那是 v2 的离线算法，
     * 加上它会把所有正常通过的用户判成失败。
     */
    public static function validate(string $challenge, string $validate, string $seccode): bool
    {
        $status = (int) ($_SESSION['gt_status'] ?? -1);
        $expected = (string) ($_SESSION['gt_challenge'] ?? '');
        $issued = $_SESSION['gt_challenges'] ?? [];
        // 无论成败，本挑战只允许消费一次（raw 保留到校验结束）
        unset($_SESSION['gt_challenge'], $_SESSION['gt_status'], $_SESSION['gt_challenges']);

        // 极验不同产品线下发的 challenge / validate 长度与字符集并不固定（32 位 hex、带分隔符、带版本前缀等），
        // 不要用正则卡格式，只做空值与长度上限校验，最终由 validate.php 判定。
        $challenge = strtolower(trim($challenge));
        $validate = strtolower(trim($validate));
        $seccode = trim($seccode);
        if ($challenge === '' || strlen($challenge) > 200 || $validate === '' || strlen($validate) > 200) {
            error_log('[geetest] 参数缺失 len=' . strlen($challenge) . '/' . strlen($validate));
            return false;
        }
        if ($seccode === '' || strlen($seccode) > 200) {
            error_log('[geetest] seccode 缺失 len=' . strlen($seccode));
            return false;
        }
        // 会话绑定：challenge 应出现在本会话最近下发过的列表里。
        // 在线模式下极验会在交互中刷新 challenge（新手引导、失败重试），因此绑定失败只告警不作废，
        // 最终以 validate.php 的 seccode 校验为准；离线模式才强制绑定。
        $bound = ($expected !== '' && hash_equals($expected, $challenge))
            || (is_array($issued) && in_array($challenge, $issued, true));
        if (!$bound) {
            error_log('[geetest] challenge 不在本会话下发列表（status=' . $status . '）');
            if ($status !== 1) {
                return false;
            }
        }

        if ($status === 1) {
            $raw = (string) ($_SESSION['gt_raw'] ?? '');
            $attempt = static function (string $ch) use ($seccode): array {
                $resp = self::httpPost(self::API . '/validate.php', [
                    'seccode'     => $seccode,
                    'timestamp'   => time(),
                    'challenge'   => $ch,
                    'captchaid'   => env('GEETEST_ID'),
                    'json_format' => 1,
                    'sdk'         => 'php_3.0.0',
                ]);
                $obj = is_string($resp) ? json_decode($resp, true) : null;
                $ok = is_array($obj) && isset($obj['seccode']) && is_string($obj['seccode'])
                    && hash_equals(md5($seccode), $obj['seccode']);
                return [$ok, is_string($resp) ? $resp : '', $obj];
            };
            [$ok, $resp, $obj] = $attempt($challenge);
            // 兼容：若极验认原始 challenge，用下发时保存的 raw 再试一次
            if (!$ok && $raw !== '' && !hash_equals($raw, $challenge)) {
                [$ok2, $resp2] = $attempt($raw);
                if ($ok2) {
                    $ok = true;
                } elseif ($resp2 !== '') {
                    $resp = $resp2;
                }
            }
            unset($_SESSION['gt_raw']);
            if ($ok) {
                error_log('[geetest] 校验通过 user_challenge=' . mb_substr($challenge, 0, 8));
            }
            if (!$ok) {
                error_log(sprintf(
                    '[geetest] 二次校验失败 status=%d challenge=%s(%d) validate=%s(%d) seccode=%s(%d) resp=%s',
                    $status,
                    mb_substr($challenge, 0, 8), strlen($challenge),
                    mb_substr($validate, 0, 8), strlen($validate),
                    mb_substr($seccode, 0, 8), strlen($seccode),
                    mb_substr((string) $resp, 0, 160)
                ));
            }
            return $ok;
        }
        // 宕机模式本地校验（register 失败时为极验离线模式，validate 由前端按 md5 规则生成）
        return $validate !== '' && hash_equals(md5($challenge), $validate);
    }

    private static function httpGet(string $url): string|false
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_FOLLOWLOCATION => false,   // 禁跟随跳转（SSRF 纵深）
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $data = curl_exec($ch);
        curl_close($ch);
        return is_string($data) ? $data : false;
    }

    /** @param array<string,mixed> $data */
    private static function httpPost(string $url, array $data): string|false
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($data),
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        return is_string($resp) ? $resp : false;
    }
}


/**
 * 文稿文本提取与字数统计。
 * - txt：UTF-8 / UTF-8 BOM / GB18030 自动识别
 * - docx：ZipArchive 读取 word/document.xml（限制解压体积防压缩炸弹）
 * - doc：OLE2 复合文档，启发式提取正文（复杂排版建议转存 docx）
 */
final class TextExtract
{
    public const MAX_CHARS = 30000;               // 3 万字符（不含空白）
    private const MAX_XML_BYTES = 20_971_520;     // docx 解压上限 20MB

    /** 字数：去除全部空白字符后按 Unicode 码点计数（与前端算法一致） */
    public static function countChars(string $text): int
    {
        $clean = preg_replace('/\s+/u', '', $text) ?? $text;
        return mb_strlen($clean, 'UTF-8');
    }

    /** @return array{0:string,1:string} [text, error] error 为空表示成功 */
    public static function extract(string $path, string $ext): array
    {
        $ext = strtolower($ext);
        $text = match ($ext) {
            'txt'  => self::fromTxt($path),
            'docx' => self::fromDocx($path),
            'doc'  => self::fromDoc($path),
            default => '',
        };
        if ($text === '') {
            return ['', '未能从文件中提取到文本，请检查文件内容或改用粘贴文本'];
        }
        // 统一换行、剔除控制字符
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        $text = trim($text);
        if ($text === '') {
            return ['', '文件内容为空'];
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            return ['', '文件编码无法识别，请另存为 UTF-8 后重试'];
        }
        return [$text, ''];
    }

    private static function fromTxt(string $path): string
    {
        $raw = (string) file_get_contents($path);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }
        $converted = @mb_convert_encoding($raw, 'UTF-8', 'GB18030');
        return is_string($converted) ? $converted : '';
    }

    private static function fromDocx(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return '';
        }
        $idx = $zip->locateName('word/document.xml');
        if ($idx === false) {
            $zip->close();
            return '';
        }
        $stat = $zip->statIndex($idx);
        if (is_array($stat) && (int) ($stat['size'] ?? 0) > self::MAX_XML_BYTES) {
            $zip->close();
            return '';
        }
        $xml = $zip->getFromIndex($idx, self::MAX_XML_BYTES);
        $zip->close();
        if (!is_string($xml) || $xml === '') {
            return '';
        }
        // 禁 DTD / 外部实体（XXE）
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return '';
        }
        // 段落与换行标签转换为分隔符，再剥离全部标签
        $xml = preg_replace('/<w:p\b[^>]*>/i', "\n", $xml) ?? $xml;
        $xml = preg_replace('/<w:(br|tab)\b[^>]*\/?>/i', ' ', $xml) ?? $xml;
        $text = strip_tags($xml);
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function fromDoc(string $path): string
    {
        $raw = (string) file_get_contents($path, false, null, 0, 8_388_608);
        // 部分工具把 RTF 存成 .doc，先按 RTF 解析
        if (preg_match('/^\s*\{\\\\rtf/i', $raw) === 1) {
            $rtf = self::fromRtf($raw);
            if ($rtf !== '') {
                return $rtf;
            }
        }
        if (!str_starts_with($raw, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return '';
        }
        // 启发式：Word 97-2003 正文多为 UTF-16LE 连续段；扫描可读文本段
        $out = '';
        $len = strlen($raw);
        $run = '';
        for ($i = 0; $i + 1 < $len; $i += 2) {
            $cp = ord($raw[$i]) | (ord($raw[$i + 1]) << 8);
            $ok = ($cp >= 0x20 && $cp <= 0x7E)          // ASCII 可见
                || ($cp >= 0x4E00 && $cp <= 0x9FFF)     // CJK
                || ($cp >= 0x3000 && $cp <= 0x303F)     // CJK 标点
                || ($cp >= 0xFF00 && $cp <= 0xFFEF)     // 全角
                || $cp === 0x0D || $cp === 0x0A || $cp === 0x09;
            if ($ok) {
                $run .= mb_chr($cp, 'UTF-8');
            } else {
                if (mb_strlen($run) >= 12) {
                    $out .= $run . "\n";
                }
                $run = '';
            }
        }
        if (mb_strlen($run) >= 12) {
            $out .= $run;
        }
        return trim($out);
    }

    /** RTF 纯文本提取：去控制字/分组，处理 \uN 与 \'hh 转义 */
    private static function fromRtf(string $raw): string
    {
        $raw = substr($raw, 0, 4_194_304);
        // 去掉字体表、样式表等不产出正文的分组（按花括号配平，不用递归正则）
        foreach (['fonttbl', 'colortbl', 'stylesheet', 'info', 'pict'] as $dest) {
            $raw = self::stripRtfGroup($raw, $dest);
        }
        $raw = preg_replace('/\\\\\'([0-9a-fA-F]{2})/', '<<HEX:$1>>', $raw) ?? $raw;
        $raw = preg_replace('/\\\\u(-?\d+)\s?\?/', '<<U:$1>>', $raw) ?? $raw;
        $raw = preg_replace('/\\\\par\b/', "\n", $raw) ?? $raw;
        $raw = preg_replace('/\\\\tab\b/', ' ', $raw) ?? $raw;
        $raw = preg_replace('/\\\\[a-zA-Z]+-?\d*\s?/', '', $raw) ?? $raw;   // 其余控制字
        $raw = str_replace(['{', '}'], '', $raw);
        $raw = str_replace('\\', '', $raw);
        $raw = preg_replace_callback('/<<HEX:([0-9a-fA-F]{2})>>/', static function (array $m): string {
            $byte = chr((int) hexdec($m[1]));
            if ($byte === "\r" || $byte === "\n") {
                return "\n";
            }
            return $byte;
        }, $raw) ?? $raw;
        $raw = preg_replace_callback('/<<U:(-?\d+)>>/', static function (array $m): string {
            return mb_chr((int) $m[1], 'UTF-8');
        }, $raw) ?? $raw;
        $raw = str_replace('<<', '', $raw);
        $raw = preg_replace('/\n{3,}/', "\n\n", $raw) ?? $raw;
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'GB18030');
            $raw = is_string($converted) ? $converted : '';
        }
        return trim($raw);
    }

    /** 删除 RTF 中指定目标分组（如 {\fonttbl ... }），按花括号深度配平 */
    private static function stripRtfGroup(string $raw, string $dest): string
    {
        $needle = '{\\' . $dest;
        $guard = 0;
        $pos = stripos($raw, $needle);
        while ($pos !== false && $guard < 20) {
            $len = strlen($raw);
            $depth = 0;
            $end = $len - 1;
            for ($i = $pos; $i < $len; $i++) {
                $prev = $i > 0 ? $raw[$i - 1] : '';
                if ($raw[$i] === '{' && $prev !== '\\') {
                    $depth++;
                } elseif ($raw[$i] === '}' && $prev !== '\\') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $i;
                        break;
                    }
                }
            }
            $raw = substr($raw, 0, $pos) . substr($raw, $end + 1);
            $pos = stripos($raw, $needle);
            $guard++;
        }
        return $raw;
    }
}



/**
 * 检测引擎适配器。契约见 docs/detect-api.md。
 *
 * 提交：POST {DETECT_API_URL}
 *   Header: Authorization: Bearer {DETECT_API_KEY}
 *   Body:   {"task_code","title","author","text","consent"}
 *   响应 A（同步）: {"status":"done","rate":23.5,"report":{...}}
 *   响应 B（异步）: {"status":"processing","external_id":"..."}
 * 查询：POST {DETECT_API_URL}/query  Body: {"external_id":"..."}
 *   响应: {"status":"processing|done|failed","rate":..,"report":{...}}
 *
 * DETECT_API_URL 未配置时任务保持 pending，可由后台人工录入结果，
 * 或配置后由 cron/poll_tasks.php 补交。
 */
final class DetectApi
{
    public static function enabled(): bool
    {
        return env('DETECT_API_URL') !== '';
    }

    /** 后台异步触发单个任务（不占用请求线程，失败由 cron 兜底） */
    public static function dispatch(int $taskId): void
    {
        if (!self::enabled() || !function_exists('exec')) {
            return;
        }
        $php = (string) (env('PHP_CLI') ?: '/www/server/php/82/bin/php');
        if (!is_file($php)) {
            return;
        }
        $cmd = sprintf(
            'nohup %s %s cron --task=%d > /dev/null 2>&1 &',
            escapeshellarg($php),
            escapeshellarg(BASE_PATH . '/console.php'),
            $taskId
        );
        @exec($cmd);
    }

    /** 提交任务；网络失败不抛出，任务留待 cron 重试 */
    public static function submit(int $taskId): void
    {
        if (!self::enabled()) {
            return;
        }
        $t = Db::one('SELECT id, task_code, title, author_name, content, consent_snapshot, status FROM tasks WHERE id = :id', ['id' => $taskId]);
        if ($t === null || !in_array($t['status'], ['pending', 'failed'], true)) {
            return;
        }
        $resp = self::httpJson(env('DETECT_API_URL'), [
            'task_code' => $t['task_code'],
            'title'     => $t['title'],
            'author'    => $t['author_name'],
            'text'      => $t['content'],
            'consent'   => (int) $t['consent_snapshot'] === 1,
        ]);
        if (!is_array($resp)) {
            return;
        }
        if (($resp['status'] ?? '') === 'done' && isset($resp['rate'])) {
            self::finish($taskId, (float) $resp['rate'], $resp['report'] ?? null);
        } elseif (($resp['status'] ?? '') === 'processing' && isset($resp['external_id'])) {
            Db::run(
                'UPDATE tasks SET status = :s, external_id = :ext, updated_at = :now WHERE id = :id',
                ['s' => 'processing', 'ext' => mb_substr((string) $resp['external_id'], 0, 120), 'now' => date('Y-m-d H:i:s'), 'id' => $taskId]
            );
        }
    }

    /** 轮询异步结果（cron 调用） */
    public static function poll(int $taskId): void
    {
        if (!self::enabled()) {
            return;
        }
        $t = Db::one('SELECT id, external_id, status FROM tasks WHERE id = :id', ['id' => $taskId]);
        if ($t === null || $t['status'] !== 'processing' || $t['external_id'] === '') {
            return;
        }
        $resp = self::httpJson(rtrim(env('DETECT_API_URL'), '/') . '/query', ['external_id' => $t['external_id']]);
        if (!is_array($resp)) {
            return;
        }
        if (($resp['status'] ?? '') === 'done' && isset($resp['rate'])) {
            self::finish($taskId, (float) $resp['rate'], $resp['report'] ?? null);
        } elseif (($resp['status'] ?? '') === 'failed') {
            Db::run(
                'UPDATE tasks SET status = :s, fail_reason = :r, updated_at = :now WHERE id = :id',
                ['s' => 'failed', 'r' => '引擎返回失败', 'now' => date('Y-m-d H:i:s'), 'id' => $taskId]
            );
        }
    }

    /** 写入结果（服务端夹取 0–100，报告 JSON 深度受限） */
    public static function finish(int $taskId, float $rate, mixed $report): void
    {
        $rate = max(0.0, min(100.0, $rate));
        // 报告编辑密码：首次生成后固定，作为 PDF 的 owner 密码（打开免密、编辑需密码）
        $pass = '';
        $cur = Db::one('SELECT report_pass FROM tasks WHERE id = :id', ['id' => $taskId]);
        if (is_array($cur)) {
            $pass = (string) ($cur['report_pass'] ?? '');
        }
        if ($pass === '') {
            $pass = strtoupper(bin2hex(random_bytes(4)));
        }
        $json = null;
        if ($report !== null) {
            $encoded = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_string($encoded) && strlen($encoded) <= 2_000_000) {
                $json = $encoded;
            }
        }
        Db::run(
            'UPDATE tasks SET status = :s, aigc_rate = :rate, report_json = :rj, report_pass = :pw, fail_reason = :fr, updated_at = :now WHERE id = :id',
            ['s' => 'done', 'rate' => number_format($rate, 2, '.', ''), 'rj' => $json, 'pw' => $pass, 'fr' => '', 'now' => date('Y-m-d H:i:s'), 'id' => $taskId]
        );
    }

    /**
     * 生成加密 PDF 报告：POST {DETECT_API_URL}/report/pdf
     * 引擎侧 WeasyPrint 渲染 + pikepdf 加密（user 密码为空、owner 密码为报告密码）。
     * 返回 PDF 二进制；失败返回 null。
     */
    public static function reportPdf(array $payload): ?string
    {
        if (!self::enabled()) {
            return null;
        }
        $url = rtrim(env('DETECT_API_URL'), '/') . '/report/pdf';
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . env('DETECT_API_KEY')],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if (!is_string($resp) || $code !== 200 || strpos($type, 'application/pdf') === false || strlen($resp) < 1000) {
            error_log('[report-pdf] code=' . $code . ' type=' . $type);
            return null;
        }
        return $resp;
    }

    /** @param array<string,mixed> $body */
    private static function httpJson(string $url, array $body): mixed
    {
        // SSRF：仅允许 https/http 且主机为配置值（配置由运维掌控，不接受用户输入）
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . env('DETECT_API_KEY')],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($resp) || $code !== 200) {
            return null;
        }
        return json_decode($resp, true, 32);
    }
}

// ================================================================
// 公共辅助
// ================================================================

Db::connect([
    'dsn'  => sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', env('DB_HOST', '127.0.0.1'), env('DB_PORT', '3306'), env('DB_NAME', 'wenjian')),
    'user' => env('DB_USER'),
    'pass' => env('DB_PASS'),
]);

Auth::startSession();
Auth::checkIdle(604800);

define('CSP_NONCE', rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_')));

function e(mixed $v): string
{
    return Output::e($v);
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** 安全响应头：CSP 内联脚本走 nonce，外部脚本仅放行极验 */
function security_headers(): void
{
    if (headers_sent() || PHP_SAPI === 'cli') {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
    // 极验 v3 的皮肤 CSS / 校验资源来自 static.geetest.com 与 static.geevisit.com
    // （含 *.geevisit.com 备用域名），三者都必须放行，否则验证码会停在“正在加载验证码…”。
    header(
        "Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' 'nonce-" . CSP_NONCE . "' https://static.geetest.com https://*.geetest.com https://static.geevisit.com https://*.geevisit.com; "
        . "style-src 'self' 'unsafe-inline' https://miaoda.feishu.cn https://static.geetest.com https://*.geetest.com https://static.geevisit.com https://*.geevisit.com; "
        . "font-src 'self' data: https://miaoda.feishu.cn https://sf3-scmcdn-cn.feishucdn.com; "
        . "img-src 'self' data: blob: https://*.geetest.com https://*.geevisit.com; "
        . "connect-src 'self' https://*.geetest.com https://*.geevisit.com; "
        . "frame-src https://*.geetest.com https://*.geevisit.com; "
        . "object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'"
    );
    if (Output::isHttps()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function url(string $p, array $q = []): string
{
    $qs = http_build_query(array_merge(['p' => $p], $q));
    return ENTRY . '?' . $qs;
}

/**
 * 头像 URL：文件不存在时返回空串，避免前端出现破图（例如历史文件被清理后）。
 */
function avatar_url(array $user): string
{
    $name = (string) ($user['avatar'] ?? '');
    if (preg_match('/^[0-9a-f]{32}\.(jpg|jpeg|png|webp|gif)$/', $name) !== 1) {
        return '';
    }
    if (!is_file(BASE_PATH . '/uploads/avatars/' . $name)) {
        return '';
    }

    return url('avatar', ['f' => $name]);
}

/**
 * 头像在线裁剪器：公共弹层 + 脚本（控制台布局与登录布局各调用一次）。
 * 交互：拖动移动、滚轮/滑块缩放，确认后由 canvas 生成 512×512 的 JPEG，
 * 通过 DataTransfer 写回 <input type=file>，后续表单逻辑完全不变。
 */
function avatar_cropper_assets(): void
{
    ?>
<style>
.crop-modal{position:fixed;inset:0;background:rgba(32,33,36,.44);display:none;align-items:center;justify-content:center;z-index:80;padding:16px}
.crop-modal.show{display:flex}
.crop-card{width:100%;max-width:368px;background:var(--surface,#fff);border-radius:28px;padding:20px;box-shadow:0 12px 32px rgba(0,0,0,.18);max-height:100%;overflow:auto}
@media (max-width:420px){.crop-card{padding:16px;border-radius:24px}.crop-card h2{font-size:17px}}
.crop-card h2{font-size:18px;margin:0 0 4px}
.crop-stage{position:relative;width:300px;height:300px;margin:14px auto 10px;border-radius:24px;overflow:hidden;background:#eceff3;touch-action:none}
.crop-stage canvas{display:block}
.crop-mask{position:absolute;inset:0;border-radius:24px;box-shadow:none;background:none;pointer-events:none}
.crop-ring{position:absolute;inset:0;border-radius:24px;border:2px dashed #fff;box-shadow:0 0 0 1px rgba(32,33,36,.38), inset 0 0 0 1px rgba(32,33,36,.38);pointer-events:none}
.crop-ring::before,.crop-ring::after{content:"";position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);border:1px solid rgba(255,255,255,.35);pointer-events:none}
.crop-ring::before{width:70%;height:70%;border-radius:50%}
.crop-ring::after{width:1px;height:1px;border:0}
.crop-zoom{width:100%;margin:6px 0 4px;accent-color:var(--primary,#0b57d0)}
.crop-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:12px}
</style>
<div class="crop-modal" id="cropModal" role="dialog" aria-modal="true" aria-labelledby="cropTitle">
  <div class="crop-card">
    <h2 id="cropTitle">裁剪头像</h2>
    <p class="hint" style="margin:0">拖动图片调整位置，滚轮或滑块缩放，最终按正方形裁切；头像在站点内以圆形展示，虚线框内为最终头像范围。</p>
    <div class="crop-stage" id="cropStage">
      <canvas id="cropCanvas" width="300" height="300"></canvas>
      <div class="crop-ring"></div>
      <div class="crop-mask"></div>
    </div>
    <input type="range" class="crop-zoom" id="cropZoom" min="100" max="320" value="100" aria-label="缩放">
    <p class="hint" id="cropHint" style="margin:0"></p>
    <div class="crop-actions">
      <button type="button" class="btn btn-text" id="cropCancel">取消</button>
      <button type="button" class="btn btn-filled" id="cropSave">使用这张</button>
    </div>
  </div>
</div>
<script nonce="<?= CSP_NONCE ?>">
(function () {
  'use strict';
  var modal = document.getElementById('cropModal');
  if (modal && modal.parentNode !== document.body) {
    document.body.appendChild(modal);
  }
  var stage = document.getElementById('cropStage');
  var canvas = document.getElementById('cropCanvas');
  var zoomEl = document.getElementById('cropZoom');
  var hintEl = document.getElementById('cropHint');
  if (!modal || !stage || !canvas || !window.openAvatarCropper) {
    // 首次加载时定义入口
  }
  var SIZE = Math.max(200, Math.min(300, (window.innerWidth || 360) - 96));
  var DPR = Math.min(2, window.devicePixelRatio || 1);
  canvas.width = SIZE * DPR;
  canvas.height = SIZE * DPR;
  canvas.style.width = SIZE + 'px';
  canvas.style.height = SIZE + 'px';
  stage.style.width = SIZE + 'px';
  stage.style.height = SIZE + 'px';
  var ctx = canvas.getContext('2d');

  var img = null, minScale = 1, scale = 1, ox = 0, oy = 0;
  var dragging = false, lastX = 0, lastY = 0, targetInput = null;

  function clamp() {
    var w = img.width * scale, h = img.height * scale;
    ox = Math.min(0, Math.max(SIZE - w, ox));
    oy = Math.min(0, Math.max(SIZE - h, oy));
  }

  function draw() {
    ctx.setTransform(DPR, 0, 0, DPR, 0, 0);
    ctx.clearRect(0, 0, SIZE, SIZE);
    if (!img) return;
    ctx.drawImage(img, ox, oy, img.width * scale, img.height * scale);
  }

  function setScale(next, cx, cy) {
    var clamped = Math.min(minScale * 3.2, Math.max(minScale, next));
    if (clamped === scale) return;
    cx = cx === undefined ? SIZE / 2 : cx;
    cy = cy === undefined ? SIZE / 2 : cy;
    ox = cx - (cx - ox) * (clamped / scale);
    oy = cy - (cy - oy) * (clamped / scale);
    scale = clamped;
    clamp();
    draw();
  }

  window.openAvatarCropper = function (file, input) {
    targetInput = input || document.getElementById('avatarFile');
    var url = URL.createObjectURL(file);
    var im = new Image();
    im.onload = function () {
      img = im;
      minScale = Math.max(SIZE / im.width, SIZE / im.height);
      scale = minScale;
      ox = (SIZE - im.width * scale) / 2;
      oy = (SIZE - im.height * scale) / 2;
      zoomEl.value = '100';
      hintEl.textContent = im.width + ' × ' + im.height + ' 像素';
      hintEl.className = 'hint';
      draw();
      modal.classList.add('show');
    };
    im.onerror = function () {
      URL.revokeObjectURL(url);
      (window.toast ? window.toast('图片无法解析，请换一张') : alert('图片无法解析，请换一张'));
    };
    im.src = url;
    im.dataset && (im.dataset.revoke = url);
  };

  stage.addEventListener('pointerdown', function (e) {
    if (!img) return;
    dragging = true;
    lastX = e.clientX;
    lastY = e.clientY;
    stage.setPointerCapture && stage.setPointerCapture(e.pointerId);
  });
  stage.addEventListener('pointermove', function (e) {
    if (!dragging || !img) return;
    ox += e.clientX - lastX;
    oy += e.clientY - lastY;
    lastX = e.clientX;
    lastY = e.clientY;
    clamp();
    draw();
  });
  function endDrag(e) {
    dragging = false;
    if (e && e.pointerId && stage.releasePointerCapture) {
      try { stage.releasePointerCapture(e.pointerId); } catch (err) {}
    }
  }
  stage.addEventListener('pointerup', endDrag);
  stage.addEventListener('pointercancel', endDrag);
  stage.addEventListener('wheel', function (e) {
    if (!img) return;
    e.preventDefault();
    var rect = stage.getBoundingClientRect();
    var cx = e.clientX - rect.left, cy = e.clientY - rect.top;
    setScale(scale * (e.deltaY < 0 ? 1.12 : 0.9), cx, cy);
    zoomEl.value = String(Math.round((scale / minScale) * 100));
  }, { passive: false });
  zoomEl.addEventListener('input', function () {
    if (!img) return;
    setScale(minScale * (Number(zoomEl.value) / 100));
  });

  function close() {
    modal.classList.remove('show');
    if (img && img.dataset && img.dataset.revoke) {
      URL.revokeObjectURL(img.dataset.revoke);
    }
    img = null;
  }
  document.getElementById('cropCancel').addEventListener('click', function () {
    if (targetInput) targetInput.value = '';
    close();
  });
  modal.addEventListener('click', function (e) {
    if (e.target === modal) {
      if (targetInput) targetInput.value = '';
      close();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal.classList.contains('show')) {
      if (targetInput) targetInput.value = '';
      close();
    }
  });

  document.getElementById('cropSave').addEventListener('click', function () {
    if (!img || !targetInput) return;
    var OUT = 512;
    var out = document.createElement('canvas');
    out.width = OUT;
    out.height = OUT;
    var g = out.getContext('2d');
    var ratio = OUT / SIZE;
    g.fillStyle = '#ffffff';
    g.fillRect(0, 0, OUT, OUT);
    g.drawImage(img, ox * ratio, oy * ratio, img.width * scale * ratio, img.height * scale * ratio);
    out.toBlob(function (blob) {
      if (!blob) { if (window.toast) { window.toast('裁剪失败，请重试'); } else { alert('裁剪失败，请重试'); } return; }
      var cropped = new File([blob], 'avatar.jpg', { type: 'image/jpeg' });
      try {
        var dt = new DataTransfer();
        dt.items.add(cropped);
        targetInput.files = dt.files;
      } catch (err) {
        if (window.toast) { window.toast('当前浏览器不支持裁剪上传，请换用新版浏览器'); } else { alert('当前浏览器不支持裁剪上传，请换用新版浏览器'); }
        return;
      }
      var preview = document.getElementById('avatarPreview');
      var hint = document.getElementById('avatarHint');
      if (preview) {
        preview.innerHTML = '';
        var pv = document.createElement('img');
        pv.src = URL.createObjectURL(blob);
        pv.alt = '头像预览';
        preview.appendChild(pv);
        preview.style.border = '0';
      }
      if (hint) {
        hint.textContent = '已裁剪为 1:1，保存后生效';
        hint.className = 'hint ok';
      }
      close();
    }, 'image/jpeg', 0.92);
  });
})();
</script>
<?php
}

function current_user(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $uid = Auth::userId();
    if ($uid === null) {
        return $cache = null;
    }
    $u = Db::one(
        'SELECT id, email, nickname, bio, avatar, role, status, profile_completed, data_consent FROM users WHERE id = :id AND status = 1',
        ['id' => $uid]
    );
    if ($u === null) {
        Auth::logout();
    }
    return $cache = $u;
}

function require_user(bool $needProfile = true): array
{
    $uid = Auth::userId();
    $u = $uid === null ? null : current_user();
    if ($u === null) {
        redirect('login');
    }
    if ($needProfile && (int) $u['profile_completed'] === 0) {
        redirect('complete');
    }
    return $u;
}

function require_admin(): array
{
    $u = require_user();
    if ($u['role'] !== 'admin') {
        http_response_code(403);
        exit('无权访问');
    }
    return $u;
}

/** 站内路由跳转（白名单字符，阻断开放重定向） */
function redirect(string $p, array $q = []): never
{
    if (preg_match('/^[a-z_]{1,32}$/', $p) !== 1) {
        $p = '';
    }
    header('Location: ' . ($p === '' ? ENTRY : url($p, $q)), true, 302);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function require_post_csrf(bool $rotate = false): void
{
    if (!is_post()) {
        http_response_code(405);
        exit('Method Not Allowed');
    }
    $token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    if (!Csrf::check($token, $rotate)) {
        Output::json(['code' => 403, 'message' => '请求已过期，请刷新页面后重试'], 403);
    }
}

function csrf_field(): string
{
    return Csrf::field();
}

function flash(string $type, string $msg): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'msg' => $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return is_array($f) ? $f : [];
}

/** 渲染：视图函数 + 布局（console / auth） */
function render(string $view, array $data = [], string $layout = 'console'): void
{
    $fn = 'view_' . $view;
    if (!function_exists($fn)) {
        throw new RuntimeException('视图不存在');
    }
    security_headers();
    ob_start();
    $fn($data);
    $content = ob_get_clean();
    $flashes = take_flashes();
    if ($layout === 'auth') {
        layout_auth($data, $content, $flashes);
    } else {
        layout_console($data, $content, $flashes);
    }
}

function admin_log(int $adminId, string $action, string $target = '', string $detail = ''): void
{
    Db::run(
        'INSERT INTO admin_logs (admin_id, action, target, detail, ip, created_at) VALUES (:a, :act, :t, :d, :ip, :now)',
        ['a' => $adminId, 'act' => $action, 't' => mb_substr($target, 0, 120), 'd' => mb_substr($detail, 0, 500), 'ip' => client_ip(), 'now' => date('Y-m-d H:i:s')]
    );
}

function mask_email(string $email): string
{
    $at = strpos($email, '@');
    if ($at === false || $at < 1) {
        return '***';
    }
    $local = substr($email, 0, $at);
    $show = mb_substr($local, 0, min(2, mb_strlen($local)));
    return $show . '***' . substr($email, $at);
}

function pager(int $max = 50): array
{
    $page = Input::int($_GET['page'] ?? 1, 1, 10000) ?? 1;
    $size = Db::limit($_GET['size'] ?? 20, 20, $max);
    return [$page, $size, ($page - 1) * $size];
}

function task_status_tag(string $status): string
{
    return match ($status) {
        'done'       => '<span class="tag green">已完成</span>',
        'processing' => '<span class="tag blue">检测中</span>',
        'pending'    => '<span class="tag orange">排队中</span>',
        'failed'     => '<span class="tag red">失败</span>',
        default      => '<span class="tag">未知</span>',
    };
}

function ticket_status_tag(string $status): string
{
    return match ($status) {
        'open'     => '<span class="tag orange">待回复</span>',
        'answered' => '<span class="tag green">已回复</span>',
        'closed'   => '<span class="tag">已关闭</span>',
        default    => '<span class="tag">未知</span>',
    };
}

function ticket_category_name(string $c): string
{
    return match ($c) {
        'account' => '账号问题',
        'task'    => '检测任务',
        'report'  => '报告疑问',
        default   => '其他',
    };
}

/** 草稿清理（创建任务流程） */
function clear_draft(): void
{
    $d = $_SESSION['draft'] ?? null;
    if (is_array($d) && ($d['file'] ?? '') !== '') {
        $p = BASE_PATH . '/uploads/tmp/' . basename((string) $d['file']);
        if (is_file($p)) {
            @unlink($p);
        }
    }
    unset($_SESSION['draft']);
}

// ================================================================
// 视图函数
// ================================================================

function view_login(array $d): void { extract($d, EXTR_SKIP); ?>
<h1>邮箱验证登录</h1>
<?php if ($error !== ''): ?><div class="alert err" style="margin-top:12px"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="<?= e(ENTRY) ?>?p=login" id="loginForm" style="margin-top:18px">
  <?= csrf_field() ?>
  <div class="field">
    <label for="email">邮箱</label>
    <div class="input">
      <svg class="i i-20"><use href="#i-mail"/></svg>
      <input type="email" id="email" name="email" required maxlength="254" autocomplete="email" placeholder="name@qq.com" value="<?= e($emailPrefill) ?>">
    </div>
  </div>
  <div class="field">
    <label for="code">验证码</label>
    <div class="code-row">
      <div class="input">
        <svg class="i i-20"><use href="#i-shield"/></svg>
        <input type="text" id="code" name="code" required inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" placeholder="6 位数字">
      </div>
      <button type="button" class="btn btn-tonal" id="sendBtn" style="flex:0 0 auto">获取验证码</button>
    </div>
    <p class="hint" id="sendHint"></p>
  </div>
  <button type="submit" class="btn btn-filled" style="width:100%">登录 / 注册</button>
</form>
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <symbol id="i-mail" viewBox="0 0 24 24"><rect x="3.5" y="5.5" width="17" height="13" rx="2"/><path d="m4.5 7 7.5 6 7.5-6"/></symbol>
  <symbol id="i-shield" viewBox="0 0 24 24"><path d="M12 3.5 19 6v6c0 4.4-3 7.6-7 9-4-1.4-7-4.6-7-9V6z"/><path d="m8.8 11.8 2.3 2.3 4.1-4.5"/></symbol>
</svg>
<?php }

function view_complete(array $d): void { extract($d, EXTR_SKIP); ?>
<h1>完善个人资料</h1>
<?php if ($error !== ''): ?><div class="alert err" style="margin-top:12px"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="<?= e(ENTRY) ?>?p=complete" enctype="multipart/form-data" id="profileForm" style="margin-top:18px">
  <?= csrf_field() ?>
  <div class="field" style="text-align:center">
    <label for="avatarFile" style="text-align:center">头像（必填，jpg / png / webp ≤ 10MB，上传后可裁剪）</label>
    <button type="button" class="avatar lg" id="avatarPreview" style="margin:8px auto;border:1.5px dashed var(--outline)" aria-label="选择头像图片">
      <svg class="i" style="color:var(--on-surface-muted)"><use href="#i-upload"/></svg>
    </button>
    <input type="file" id="avatarFile" name="avatar" accept="image/jpeg,image/png,image/webp" required style="display:none">
    <p class="hint" id="avatarHint">点击上传头像</p>
  </div>
  <div class="field">
    <label for="nickname">昵称（2–20 字符）</label>
    <div class="input"><input type="text" id="nickname" name="nickname" required minlength="2" maxlength="20" placeholder="怎么称呼你"></div>
  </div>
  <div class="field">
    <label for="bio">个人简介（2–200 字符）</label>
    <textarea class="input-area" id="bio" name="bio" required minlength="2" maxlength="200" style="min-height:96px" placeholder="一句话介绍自己，例如：某某大学中文系在读"></textarea>
  </div>
  <button type="submit" class="btn btn-filled" style="width:100%">进入控制台</button>
</form>
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <symbol id="i-upload" viewBox="0 0 24 24"><path d="M12 16V5"/><path d="M6.8 9.8 12 4.6l5.2 5.2"/><path d="M4.5 15.5V18a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-2.5"/></symbol>
</svg>
<?php }

function view_create(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="steps">
  <span class="step <?= $stepNo === 1 ? 'on' : 'done' ?>"><span class="n">1</span>提交内容</span>
  <span class="step-line"></span>
  <span class="step <?= $stepNo === 2 ? 'on' : '' ?>"><span class="n">2</span>信息与人机验证</span>
  <span class="step-line"></span>
  <span class="step"><span class="n">3</span>创建完成</span>
</div>

<?php if ($error !== ''): ?><div class="alert err"><?= e($error) ?></div><?php endif; ?>

<?php if ($stepNo === 1): ?>
<div class="card">
  <div class="card-head"><div><h2>选择提交方式</h2><p>文档支持 docx / doc / txt，大小不超过 10MB；文本不超过 30000 字</p></div></div>
  <div class="mode-grid mb14">
    <button type="button" class="mode-card" id="modeUpload" aria-pressed="true">
      <svg class="i"><use href="#i-upload"/></svg>
      <b>上传文档</b><span>适合完整论文，自动提取正文</span>
    </button>
    <button type="button" class="mode-card" id="modeText" aria-pressed="false">
      <svg class="i"><use href="#i-text"/></svg>
      <b>粘贴文本</b><span>适合章节或片段，直接粘贴正文</span>
    </button>
  </div>

  <form method="post" action="<?= e(ENTRY) ?>?p=create" enctype="multipart/form-data" id="uploadPanel">
    <?= csrf_field() ?>
    <input type="hidden" name="step" value="source">
    <input type="hidden" name="mode" value="upload">
    <div class="dropzone" id="dropzone" role="button" tabindex="0" aria-label="选择或拖入文档">
      <svg class="i"><use href="#i-upload"/></svg>
      <b id="dzTitle">点击选择或拖入文档</b>
      <span id="dzSub">docx / doc / txt · ≤ 10MB · 正文 ≤ 30000 字</span>
    </div>
    <input type="file" id="docFile" name="doc" accept=".docx,.doc,.txt" style="display:none">
    <p class="hint" id="fileHint"></p>
    <button type="submit" class="btn btn-filled mt14" id="uploadNext" disabled>下一步</button>
  </form>

  <form method="post" action="<?= e(ENTRY) ?>?p=create" id="textPanel" style="display:none">
    <?= csrf_field() ?>
    <input type="hidden" name="step" value="source">
    <input type="hidden" name="mode" value="text">
    <textarea class="input-area" name="text" id="pasteText" maxlength="200000" placeholder="在此粘贴论文正文（仅支持纯文本，不含空白字符最多 30000 字）"></textarea>
    <p class="counter" id="charCounter">0 / 30000 字</p>
    <button type="submit" class="btn btn-filled mt8" id="textNext" disabled>下一步</button>
  </form>
</div>

<?php else: ?>
<div class="card">
  <div class="card-head"><div><h2>填写论文信息</h2><p>确认内容无误后完成人机验证并提交</p></div></div>
  <div class="sub-block mb14">
    <div class="flex-between">
      <div class="flex">
        <span class="ico" style="width:36px;height:36px;border-radius:var(--r-1);background:var(--surface-3);display:grid;place-items:center"><svg class="i i-20"><use href="#i-doc"/></svg></span>
        <div>
          <b style="font-size:13.5px"><?= $draft['source'] === 'upload' ? e($draft['orig']) : '粘贴文本' ?></b>
          <p class="small muted">共 <span class="mono"><?= number_format((int) $draft['chars']) ?></span> 字（不含空白）</p>
        </div>
      </div>
      <form method="post" action="<?= e(ENTRY) ?>?p=create">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="reset">
        <button type="submit" class="btn btn-text btn-sm">重新提交内容</button>
      </form>
    </div>
  </div>

  <form method="post" action="<?= e(ENTRY) ?>?p=create" id="finishForm">
    <?= csrf_field() ?>
    <input type="hidden" name="step" value="finish">
    <div class="field">
      <label for="title">论文标题（必填，≤120 字符）</label>
      <div class="input"><input type="text" id="title" name="title" required maxlength="120" placeholder="例如：基于深度学习的文本生成检测研究"></div>
    </div>
    <div class="field">
      <label for="author">作者姓名（必填，≤60 字符）</label>
      <div class="input"><input type="text" id="author" name="author" required maxlength="60" placeholder="论文署名作者"></div>
    </div>
    <div class="field">
      <label>人机验证</label>
      <div id="gt-box" style="min-height:44px"></div>
      <p class="hint" id="gt-wait">正在加载验证码…</p>
    </div>
    <button type="submit" class="btn btn-filled" id="finishBtn">完成并创建任务</button>
  </form>
</div>
<script type="application/json" id="gt-data"><?= Output::js($gtInit) ?></script>
<script src="https://static.geetest.com/static/tools/gt.js"></script>
<?php endif; ?>
<?php }

function view_tasks(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="card mb14" style="padding:14px 20px">
  <form method="get" action="<?= e(ENTRY) ?>" class="flex"><input type="hidden" name="p" value="tasks">
    <div class="input grow" style="height:46px">
      <svg class="i i-20"><use href="#i-eye"/></svg>
      <input type="search" name="q" value="<?= e($q) ?>" maxlength="60" placeholder="搜索标题或任务编码" aria-label="搜索任务">
    </div>
    <button type="submit" class="btn btn-tonal btn-sm" style="height:46px">搜索</button>
    <a class="btn btn-filled btn-sm" style="height:46px" href="<?= e(ENTRY) ?>?p=create"><svg class="i i-18"><use href="#i-plus"/></svg>创建任务</a>
  </form>
</div>

<div class="card" style="padding:8px 20px 14px">
  <?php if ($rows === []): ?>
  <div class="empty">
    <svg class="i"><use href="#i-list"/></svg>
    <?= $q !== '' ? '没有匹配的任务，换个关键词试试' : '还没有检测任务' ?><br>
    <a class="btn btn-tonal btn-sm mt14" href="<?= e(ENTRY) ?>?p=create">创建第一个任务</a>
  </div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="table">
    <colgroup><col style="width:24%"><col style="width:34%"><col style="width:20%"><col style="width:22%"></colgroup>
    <thead><tr><th>编码</th><th>标题</th><th>AIGC 疑似率</th><th class="r">操作</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="mono small"><?= e($r['task_code']) ?></td>
        <td title="<?= e($r['title']) ?>"><?= e($r['title']) ?></td>
        <td>
          <?php if ($r['status'] === 'done' && $r['aigc_rate'] !== null): ?>
            <b class="mono"><?= e(number_format((float) $r['aigc_rate'], 2)) ?>%</b>
          <?php else: ?>
            <?= task_status_tag((string) $r['status']) ?>
          <?php endif; ?>
        </td>
        <td class="r"><a class="btn btn-tonal btn-sm" href="<?= e(ENTRY) ?>?p=report&id=<?= (int) $r['id'] ?>">查看详情报告</a></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php
  $pages = max(1, (int) ceil($total / $size));
  if ($pages > 1): ?>
  <div class="pager">
    <span>第 <?= $page ?> / <?= $pages ?> 页</span>
    <?php if ($page > 1): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=tasks&page=<?= $page - 1 ?>&amp;q=<?= e(rawurlencode($q)) ?>">上一页</a><?php endif; ?>
    <?php if ($page < $pages): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=tasks&page=<?= $page + 1 ?>&amp;q=<?= e(rawurlencode($q)) ?>">下一页</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php }

function view_report(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="flex mb14">
  <a class="btn btn-text btn-sm" href="<?= e(ENTRY) ?>?p=tasks"><svg class="i i-18"><use href="#i-back"/></svg>返回任务列表</a>
</div>

<?php if ($t['status'] === 'pending' || $t['status'] === 'processing'): ?>
<div class="alert info">
  <svg class="i i-18" style="margin-top:2px"><use href="#i-clock"/></svg>
  <span>任务<?= $t['status'] === 'pending' ? '已进入队列' : '正在检测' ?>，通常 1–3 分钟完成，本页会自动刷新。</span>
</div>
<script nonce="<?= e(CSP_NONCE) ?>">setTimeout(function () { location.reload(); }, 5000);</script>
<?php elseif ($t['status'] === 'failed'): ?>
<div class="alert err"><svg class="i i-18" style="margin-top:2px"><use href="#i-shield"/></svg><span>检测失败<?= $t['fail_reason'] !== '' ? '：' . e($t['fail_reason']) : '' ?>。可通过工单系统联系我们重新处理。</span></div>
<?php endif; ?>

<div class="card mb14">
  <div class="card-head">
    <div><h2><?= e($t['title']) ?></h2><p>作者：<?= e($t['author_name']) ?> · 提交于 <?= e($t['created_at']) ?></p></div>
    <?= task_status_tag((string) $t['status']) ?>
  </div>
  <?php if ($t['status'] === 'done' && $t['aigc_rate'] !== null):
      $rate = (float) $t['aigc_rate'];
      $level = $rate >= 60 ? 'risk' : ($rate >= 30 ? 'warn' : '');
      $levelText = $rate >= 60 ? '疑似度较高，建议重点复核' : ($rate >= 30 ? '存在一定疑似段落，建议自查' : '疑似度较低');
  ?>
  <div class="gauge">
    <div>
      <div class="val mono"><?= e(number_format($rate, 2)) ?><small> %</small></div>
      <p class="small muted">AIGC 疑似率</p>
    </div>
    <div class="grow" style="min-width:220px">
      <div class="progress <?= $level ?>"><span style="width:<?= e((string) $rate) ?>%"></span></div>
      <p class="small muted mt8"><?= e($levelText) ?>（结果仅供参考，不构成学术认定）</p>
    </div>
  </div>
  <?php else: ?>
  <p class="muted small">暂无检测结果</p>
  <?php endif; ?>
</div>

<div class="grid c2">
  <div class="card">
    <div class="card-head"><div><h2>任务信息</h2></div></div>
    <div class="set-row"><div class="txt"><b>任务编码</b></div><span class="mono small"><?= e($t['task_code']) ?></span></div>
    <div class="set-row"><div class="txt"><b>提交方式</b></div><span class="small"><?= $t['source_type'] === 'upload' ? '文档上传' : '粘贴文本' ?></span></div>
    <?php if ($t['original_filename'] !== ''): ?>
    <div class="set-row"><div class="txt"><b>原始文件</b></div><span class="small" style="max-width:50%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($t['original_filename']) ?></span></div>
    <?php endif; ?>
    <div class="set-row"><div class="txt"><b>正文字数</b></div><span class="mono small"><?= number_format((int) $t['char_count']) ?> 字</span></div>
    <div class="set-row"><div class="txt"><b>更新时间</b></div><span class="small mono"><?= e($t['updated_at']) ?></span></div>
    <?php if ($t['status'] === 'pending' || $t['status'] === 'processing'): ?>
    <a class="btn btn-tonal btn-sm mt14" href="<?= e(ENTRY) ?>?p=report&id=<?= (int) $t['id'] ?>"><svg class="i i-18"><use href="#i-refresh"/></svg>刷新状态</a>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head"><div><h2>正文预览</h2><p>前 2000 字符</p></div></div>
    <div class="text-preview"><?= e(mb_substr((string) $t['content'], 0, 2000)) ?></div>
  </div>
</div>

<?php if ($axes !== null || $dist !== null): ?>
<div class="grid c2 mt14">
  <div class="card">
    <div class="card-head"><div><h2>判定依据</h2><p>三轴信号融合结果</p></div></div>
    <div class="axis-row">
      <div class="axis-chip">
        <div class="k">语义判别轴 A（分类器）</div>
        <div class="v"><?= $axes !== null && $axes['a'] !== null ? e(number_format((float) $axes['a'], 1)) : '—' ?><small> %</small></div>
      </div>
      <div class="axis-chip">
        <div class="k">结构规整轴 B（学习模型）</div>
        <div class="v"><?= $axes !== null && $axes['b'] !== null ? e(number_format((float) $axes['b'], 1)) : '—' ?><small> %</small></div>
      </div>
      <div class="axis-chip">
        <div class="k">困惑度轴（PPL）</div>
        <div class="v"><?= $axes !== null && $axes['p'] !== null ? e(number_format((float) $axes['p'], 3)) : '—' ?><small> </small></div>
      </div>
      <div class="axis-chip">
        <div class="k">置信度</div>
        <div class="v"><?= $axes !== null && $axes['confidence'] !== null ? e(number_format((float) $axes['confidence'], 2)) : '—' ?><small> </small></div>
      </div>
    </div>
    <p class="small muted mt14" style="line-height:1.8">A 轴基于中文 AI 文本分类器（RoBERTa 系）给出整篇 AI 概率；B 轴为可解释的文体结构学习模型；PPL 轴用 Qwen2.5 语言模型评估行文困惑度。三轴经定版融合权重得到最终疑似率。</p>
  </div>
  <div class="card">
    <div class="card-head"><div><h2>AI 疑似度分布</h2><p>按句统计 · 共 <?= e((string) ($dist['total'] ?? 0)) ?> 句 · 均值 <?= e(number_format((float) ($dist['mean'] ?? 0), 1)) ?>%</p></div></div>
    <?php
    $maxCount = 1;
    if ($dist !== null) {
        foreach ($dist['buckets'] as $b) {
            $maxCount = max($maxCount, (int) $b['count']);
        }
    }
    ?>
    <div class="dist">
      <?php foreach (($dist['buckets'] ?? []) as $b):
          $lo = (int) explode('-', (string) $b['range'])[0];
          $tone = $lo >= 70 ? 'risk' : ($lo >= 40 ? 'warn' : '');
          $w = ((int) $b['count'] / $maxCount) * 100;
      ?>
      <div class="dist-row">
        <span class="mono" style="font-size:12px"><?= e((string) $b['range']) ?>%</span>
        <span class="dist-track"><span class="dist-fill <?= $tone ?>" style="width:<?= e(number_format($w, 1, '.', '')) ?>%"></span></span>
        <span class="dist-num"><?= (int) $b['count'] ?> 句</span>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="dist-legend">
      <span><i style="background:var(--tertiary)"></i>低疑似 <?= (int) ($dist['low'] ?? 0) ?> 句</span>
      <span><i style="background:var(--warn)"></i>中疑似 <?= (int) ($dist['mid'] ?? 0) ?> 句</span>
      <span><i style="background:var(--error)"></i>高疑似 <?= (int) ($dist['high'] ?? 0) ?> 句</span>
      <span>高疑似占比 <b class="mono"><?= e(number_format((float) ($dist['high_ratio'] ?? 0), 1)) ?>%</b></span>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($sentences !== []): ?>
<div class="card mt14">
  <div class="card-head"><div><h2>逐句疑似度</h2><p>左侧色条与数值表示该句的 AI 疑似度，可直接定位高风险句</p></div></div>
  <div class="sent-list">
    <?php foreach ($sentences as $sn):
        $sp = (float) $sn['p'];
        $col = $sp >= 62 ? 'var(--error)' : ($sp >= 42 ? 'var(--warn)' : 'var(--tertiary)');
    ?>
    <div class="sent-item" style="border-left-color:<?= $col ?>">
      <div class="sm"><span>#<?= (int) $sn['seq'] ?></span><span class="sp" style="color:<?= $col ?>"><?= e(number_format($sp, 1)) ?>%</span><?php if ($sn['band'] !== ''): ?><span class="tag"><?= e($sn['band']) ?>疑似</span><?php endif; ?><?php if ($sn['ppl'] !== null): ?><span>PPL <?= e(number_format((float) $sn['ppl'], 2)) ?></span><?php endif; ?></div>
      <div><?= e($sn['text']) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($t['status'] === 'done'): ?>
<div class="card mt14">
  <div class="card-head"><div><h2>PDF 检测报告</h2><p>标准三页式报告，文件已加密：打开与打印免密，内容受保护不可篡改</p></div></div>
  <div class="flex" style="gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between">
    <div class="small muted" style="line-height:1.8;max-width:640px">报告含判定档位与参考线、四档占比、片段疑似度分布图、逐句标注与检票参数，可直接用于存档或提交。<br>如需可编辑版本或修改报告内容，请通过工单提交申请。</div>
    <a class="btn btn-filled" href="<?= e(ENTRY) ?>?p=pdf&id=<?= (int) $t['id'] ?>" rel="noopener">
      <svg class="i i-18"><use href="#i-download"/></svg>下载 PDF 报告
    </a>
  </div>
</div>
<?php endif; ?>

<?php if ($segments !== []): ?>
<div class="card mt14">
  <div class="card-head"><div><h2>分段分析</h2><p>引擎标记的疑似段落（最多展示 200 段）</p></div></div>
  <?php foreach ($segments as $s): ?>
  <div class="seg">
    <div class="meta">
      <?php if ($s['rate'] !== null): ?>
      <span class="tag <?= $s['rate'] >= 60 ? 'red' : ($s['rate'] >= 30 ? 'orange' : 'green') ?>">疑似 <?= e(number_format($s['rate'], 1)) ?>%</span>
      <?php endif; ?>
      <?php if ($s['label'] !== ''): ?><span class="tag"><?= e(['A' => 'AI 生成', 'U' => '不确定', 'H' => '人类撰写', 'P' => '疑似', 'M' => '疑似'][$s['label']] ?? $s['label']) ?></span><?php endif; ?>
    </div>
    <?= e($s['text']) ?>
  </div>
  <?php endforeach; ?>
</div>
<?php elseif ($t['status'] === 'done'): ?>
<div class="card mt14">
  <div class="card-head"><div><h2>结论说明</h2></div></div>
  <p class="small" style="line-height:1.8">本次检测整体 AIGC 疑似率为 <b class="mono"><?= e(number_format((float) $t['aigc_rate'], 2)) ?>%</b>。引擎未返回分段明细；如对结果有疑问，请在工单系统中选择「报告疑问」提交工单，注明任务编码 <span class="mono"><?= e($t['task_code']) ?></span>。</p>
</div>
<?php endif; ?>
<?php }

function view_tickets(array $d): void { extract($d, EXTR_SKIP); ?>
<?php if ($error !== ''): ?><div class="alert err"><?= e($error) ?></div><?php endif; ?>
<div class="grid c2">
  <div class="card">
    <div class="card-head"><div><h2>创建工单</h2><p>描述遇到的问题，客服会尽快回复</p></div></div>
    <form method="post" action="<?= e(ENTRY) ?>?p=tickets">
      <?= csrf_field() ?>
      <div class="field">
        <label for="subject">标题（≤100 字符）</label>
        <div class="input"><input type="text" id="subject" name="subject" required maxlength="100" placeholder="一句话概括问题"></div>
      </div>
      <div class="field">
        <label for="category">问题分类</label>
        <select class="input-sel" id="category" name="category">
          <option value="account">账号问题</option>
          <option value="task">检测任务</option>
          <option value="report">报告疑问</option>
          <option value="other" selected>其他</option>
        </select>
      </div>
      <div class="field">
        <label for="body">问题描述（5–2000 字符）</label>
        <textarea class="input-area" id="body" name="body" required minlength="5" maxlength="2000" style="min-height:140px" placeholder="请描述问题经过；涉及检测任务请附上任务编码"></textarea>
      </div>
      <button type="submit" class="btn btn-filled"><svg class="i i-18"><use href="#i-send"/></svg>提交工单</button>
    </form>
  </div>

  <div class="card" style="padding:8px 20px 14px">
    <div class="card-head" style="padding-top:12px"><div><h2>我的工单</h2><p>共 <?= number_format($total) ?> 个</p></div></div>
    <?php if ($rows === []): ?>
    <div class="empty"><svg class="i"><use href="#i-ticket"/></svg>还没有工单<br><span class="small">遇到问题时在左侧创建</span></div>
    <?php else: ?>
    <?php foreach ($rows as $r): ?>
    <a class="row" href="<?= e(ENTRY) ?>?p=ticket&id=<?= (int) $r['id'] ?>">
      <span class="ico"><svg class="i i-20"><use href="#i-ticket"/></svg></span>
      <span class="txt"><b><?= e($r['subject']) ?></b><span class="sub"><?= e(ticket_category_name((string) $r['category'])) ?> · <?= e($r['updated_at']) ?></span></span>
      <?= ticket_status_tag((string) $r['status']) ?>
      <svg class="i i-18" style="color:var(--outline)"><use href="#i-chevron"/></svg>
    </a>
    <?php endforeach; ?>
    <?php $pages = max(1, (int) ceil($total / $size)); if ($pages > 1): ?>
    <div class="pager">
      <span>第 <?= $page ?> / <?= $pages ?> 页</span>
      <?php if ($page > 1): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=tickets&page=<?= $page - 1 ?>">上一页</a><?php endif; ?>
      <?php if ($page < $pages): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=tickets&page=<?= $page + 1 ?>">下一页</a><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php }

function view_ticket(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="flex-between mb14">
  <a class="btn btn-text btn-sm" href="<?= e(ENTRY) ?>?p=tickets"><svg class="i i-18"><use href="#i-back"/></svg>返回工单列表</a>
  <?php if ($ticket['status'] !== 'closed'): ?>
  <form method="post" action="<?= e(ENTRY) ?>?p=ticket&id=<?= (int) $ticket['id'] ?>" data-confirm="确定关闭该工单吗？关闭后不能再回复。">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="close">
    <button type="submit" class="btn btn-outline btn-sm">关闭工单</button>
  </form>
  <?php endif; ?>
</div>
<?php if ($error !== ''): ?><div class="alert err"><?= e($error) ?></div><?php endif; ?>

<div class="card mb14">
  <div class="card-head">
    <div><h2><?= e($ticket['subject']) ?></h2><p>创建于 <?= e($ticket['created_at']) ?></p></div>
    <?= ticket_status_tag((string) $ticket['status']) ?>
  </div>
  <?php foreach ($messages as $m): ?>
  <div class="msg <?= $m['sender_type'] === 'admin' ? 'admin' : '' ?>">
    <span class="avatar"><?= $m['sender_type'] === 'admin' ? '客' : e(mb_substr($user['nickname'], 0, 1)) ?></span>
    <div class="bubble">
      <div class="who"><span><?= $m['sender_type'] === 'admin' ? '官方客服' : e($user['nickname']) ?></span><span class="mono"><?= e($m['created_at']) ?></span></div>
      <div class="body"><?= e($m['body']) ?></div>
    </div>
  </div>
  <?php endforeach; ?>

  <?php if ($ticket['status'] !== 'closed'): ?>
  <form method="post" action="<?= e(ENTRY) ?>?p=ticket&id=<?= (int) $ticket['id'] ?>" class="mt14">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="reply">
    <textarea class="input-area" name="body" required minlength="2" maxlength="2000" style="min-height:110px" placeholder="补充说明或回复客服"></textarea>
    <button type="submit" class="btn btn-filled btn-sm mt8"><svg class="i i-18"><use href="#i-send"/></svg>发送回复</button>
  </form>
  <?php else: ?>
  <p class="hint mt14">工单已关闭。如有新问题请创建新工单。</p>
  <?php endif; ?>
</div>
<?php }

function view_settings(array $d): void { extract($d, EXTR_SKIP); ?>
<?php if ($error !== ''): ?><div class="alert err"><?= e($error) ?></div><?php endif; ?>

<div class="grid c2">
  <div class="card">
    <div class="card-head"><div><h2>个人资料</h2><p>头像与简介将展示在控制台</p></div></div>
    <form method="post" action="<?= e(ENTRY) ?>?p=settings" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="profile">
      <div class="field flex" style="gap:16px">
        <button type="button" class="avatar lg" id="avatarPreview" aria-label="更换头像">
          <?php $__avatarSrc = avatar_url($user); if ($__avatarSrc !== ''): ?><img src="<?= e($__avatarSrc) ?>" alt="当前头像"><?php else: ?><?= e(mb_substr($user['nickname'] !== '' ? $user['nickname'] : '用户', 0, 1)) ?><?php endif; ?>
        </button>
        <div>
          <b style="font-size:13.5px">点击头像更换</b>
          <p class="hint">jpg / png / webp，原图 ≤10MB，上传后可在线裁剪，不更换则留空</p>
        </div>
        <input type="file" id="avatarFile" name="avatar" accept="image/jpeg,image/png,image/webp" style="display:none">
      </div>
      <p class="hint" id="avatarHint"></p>
      <div class="field">
        <label for="nickname">昵称</label>
        <div class="input"><input type="text" id="nickname" name="nickname" required minlength="2" maxlength="20" value="<?= e($user['nickname']) ?>"></div>
      </div>
      <div class="field">
        <label for="bio">个人简介</label>
        <textarea class="input-area" id="bio" name="bio" required minlength="2" maxlength="200" style="min-height:96px"><?= e($user['bio']) ?></textarea>
      </div>
      <div class="field">
        <label>登录邮箱</label>
        <div class="input" style="color:var(--on-surface-muted)"><svg class="i i-20"><use href="#i-mail"/></svg><span class="grow" style="font-size:15px"><?= e($user['email']) ?></span><span class="tag">不可修改</span></div>
      </div>
      <button type="submit" class="btn btn-filled">保存资料</button>
    </form>
  </div>

  <div>
    <div class="card mb14">
      <div class="card-head"><div><h2>数据授权</h2><p>是否允许平台使用你的检测数据</p></div></div>
      <form method="post" action="<?= e(ENTRY) ?>?p=settings" id="consentForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="consent">
        <input type="hidden" name="consent" value="0">
        <label class="switch">
          <input type="checkbox" id="consentBox" <?= (int) $user['data_consent'] === 1 ? 'checked' : '' ?>>
          <span class="track"></span>
          <span style="font-size:13.5px">我同意将我的检测任务数据用于改进算法</span>
        </label>
        <p class="hint">仅影响此后创建的任务；已创建任务按创建时的授权状态执行。授权可随时撤回。</p>
        <button type="submit" class="btn btn-tonal btn-sm mt14">保存授权设置</button>
      </form>
    </div>

    <div class="card">
      <div class="card-head"><div><h2>账号</h2></div></div>
      <div class="set-row">
        <div class="txt"><b>退出登录</b><span>退出当前设备上的登录状态</span></div>
        <a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=logout">退出登录</a>
      </div>
      <div class="set-row">
        <div class="txt"><b style="color:var(--error)">注销账号</b><span>永久停用账号并匿名化个人信息，不可恢复</span></div>
        <button type="button" class="btn btn-danger btn-sm" id="deleteOpen">注销账号</button>
      </div>
    </div>
  </div>
</div>

<div class="modal-mask" id="deleteModal" role="dialog" aria-modal="true" aria-labelledby="delTitle">
  <div class="modal">
    <h3 id="delTitle">确认注销账号</h3>
    <p>注销后账号将被永久停用，个人信息会被匿名化，历史任务与报告将无法再访问。此操作不可恢复。我们将向 <b><?= e(mask_email($user['email'])) ?></b> 发送确认验证码。</p>
    <form method="post" action="<?= e(ENTRY) ?>?p=settings" id="deleteForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete">
      <div class="field">
        <label for="delCode">邮箱验证码</label>
        <div class="code-row">
          <div class="input"><input type="text" id="delCode" name="code" required inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="6 位数字"></div>
          <button type="button" class="btn btn-tonal" id="delSend" style="flex:0 0 auto">获取验证码</button>
        </div>
        <p class="hint" id="delHint"></p>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-outline" id="deleteCancel">再想想</button>
        <button type="submit" class="btn btn-danger">确认注销</button>
      </div>
    </form>
  </div>
</div>
<script type="application/json" id="settings-data"><?= Output::js(['email' => $user['email']]) ?></script>
<?php }

function view_admin_index(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="grid c4 mb14">
  <div class="card stat"><b class="mono"><?= number_format($stats['users']) ?></b><span>正常用户</span></div>
  <div class="card stat"><b class="mono"><?= number_format($stats['tasks']) ?></b><span>检测任务总数</span></div>
  <div class="card stat"><b class="mono"><?= number_format($stats['pending']) ?></b><span>待出结果任务</span></div>
  <div class="card stat"><b class="mono"><?= number_format($stats['tickets']) ?></b><span>待回复工单</span></div>
</div>

<div class="grid c2">
  <div class="card">
    <div class="card-head"><div><h2>最新任务</h2></div><a class="btn btn-text btn-sm" href="<?= e(ENTRY) ?>?p=admin_tasks">全部</a></div>
    <?php if ($recentTasks === []): ?><div class="empty">暂无任务</div><?php endif; ?>
    <?php foreach ($recentTasks as $r): ?>
    <a class="row" href="<?= e(ENTRY) ?>?p=admin_report&id=<?= (int) $r['id'] ?>">
      <span class="ico"><svg class="i i-20"><use href="#i-doc"/></svg></span>
      <span class="txt"><b><?= e($r['title']) ?></b><span class="sub mono"><?= e($r['task_code']) ?> · <?= e(mask_email((string) ($r['email'] ?? ''))) ?></span></span>
      <?php if ($r['status'] === 'done'): ?><b class="mono small"><?= e(number_format((float) $r['aigc_rate'], 1)) ?>%</b><?php else: ?><?= task_status_tag((string) $r['status']) ?><?php endif; ?>
    </a>
    <?php endforeach; ?>
  </div>
  <div class="card">
    <div class="card-head"><div><h2>最新工单</h2></div><a class="btn btn-text btn-sm" href="<?= e(ENTRY) ?>?p=admin_tickets">全部</a></div>
    <?php if ($recentTickets === []): ?><div class="empty">暂无工单</div><?php endif; ?>
    <?php foreach ($recentTickets as $r): ?>
    <a class="row" href="<?= e(ENTRY) ?>?p=admin_ticket&id=<?= (int) $r['id'] ?>">
      <span class="ico"><svg class="i i-20"><use href="#i-ticket"/></svg></span>
      <span class="txt"><b><?= e($r['subject']) ?></b><span class="sub"><?= e(mask_email((string) ($r['email'] ?? ''))) ?> · <?= e($r['updated_at']) ?></span></span>
      <?= ticket_status_tag((string) $r['status']) ?>
    </a>
    <?php endforeach; ?>
  </div>
</div>
<?php }

function view_admin_users(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="card mb14" style="padding:14px 20px">
  <form method="get" action="<?= e(ENTRY) ?>" class="flex"><input type="hidden" name="p" value="admin_users">
    <div class="input grow" style="height:46px"><input type="search" name="q" value="<?= e($q) ?>" maxlength="60" placeholder="搜索邮箱或昵称" aria-label="搜索用户"></div>
    <button type="submit" class="btn btn-tonal btn-sm" style="height:46px">搜索</button>
  </form>
</div>
<div class="card" style="padding:8px 20px 14px">
  <?php if ($rows === []): ?><div class="empty">没有匹配的账号</div><?php else: ?>
  <div class="table-wrap">
  <table class="table">
    <colgroup><col style="width:26%"><col style="width:16%"><col style="width:12%"><col style="width:10%"><col style="width:12%"><col style="width:24%"></colgroup>
    <thead><tr><th>邮箱</th><th>昵称</th><th>角色</th><th class="r">任务数</th><th>状态</th><th class="r">操作</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="small" title="<?= e($r['email']) ?>"><?= e($r['email']) ?></td>
        <td><?= e($r['nickname'] !== '' ? $r['nickname'] : '—') ?></td>
        <td><?= $r['role'] === 'admin' ? '<span class="tag purple">管理员</span>' : '<span class="tag">用户</span>' ?></td>
        <td class="r mono"><?= (int) $r['task_count'] ?></td>
        <td>
          <?php if ((int) $r['status'] === 1): ?><span class="tag green">正常</span>
          <?php elseif ((int) $r['status'] === 0): ?><span class="tag red">禁用</span>
          <?php else: ?><span class="tag">已注销</span><?php endif; ?>
        </td>
        <td class="r">
          <?php if ($r['role'] !== 'admin' && (int) $r['status'] !== 2 && (int) $r['id'] !== (int) $user['id']): ?>
          <form method="post" action="<?= e(ENTRY) ?>?p=admin_users" style="display:inline" data-confirm="确定<?= (int) $r['status'] === 1 ? '禁用' : '恢复' ?>该账号吗？">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <input type="hidden" name="action" value="<?= (int) $r['status'] === 1 ? 'disable' : 'enable' ?>">
            <button type="submit" class="btn <?= (int) $r['status'] === 1 ? 'btn-danger' : 'btn-tonal' ?> btn-sm"><?= (int) $r['status'] === 1 ? '禁用' : '恢复' ?></button>
          </form>
          <?php else: ?><span class="muted small">—</span><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php $pages = max(1, (int) ceil($total / $size)); if ($pages > 1): ?>
  <div class="pager"><span>第 <?= $page ?> / <?= $pages ?> 页</span>
    <?php if ($page > 1): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=admin_users&page=<?= $page - 1 ?>&amp;q=<?= e(rawurlencode($q)) ?>">上一页</a><?php endif; ?>
    <?php if ($page < $pages): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=admin_users&page=<?= $page + 1 ?>&amp;q=<?= e(rawurlencode($q)) ?>">下一页</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php }

function view_admin_tasks(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="chip-row mb14">
  <?php
  $filters = ['' => '全部', 'pending' => '排队中', 'processing' => '检测中', 'done' => '已完成', 'failed' => '失败'];
  foreach ($filters as $k => $label): ?>
  <a class="chip" href="<?= e(ENTRY) ?>?p=admin_tasks<?= $k !== '' ? '&status=' . e($k) : '' ?>" aria-pressed="<?= $status === $k ? 'true' : 'false' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</div>
<div class="card" style="padding:8px 20px 14px">
  <?php if ($rows === []): ?><div class="empty">没有匹配的任务</div><?php else: ?>
  <div class="table-wrap">
  <table class="table" style="min-width:760px">
    <colgroup><col style="width:18%"><col style="width:24%"><col style="width:16%"><col style="width:10%"><col style="width:12%"><col style="width:20%"></colgroup>
    <thead><tr><th>编码</th><th>标题</th><th>用户</th><th>疑似率</th><th>状态</th><th class="r">操作</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="mono small"><?= e($r['task_code']) ?></td>
        <td title="<?= e($r['title']) ?>"><?= e($r['title']) ?></td>
        <td class="small" title="<?= e((string) ($r['email'] ?? '')) ?>"><?= e(mask_email((string) ($r['email'] ?? ''))) ?></td>
        <td class="mono"><?= $r['aigc_rate'] !== null ? e(number_format((float) $r['aigc_rate'], 2)) . '%' : '—' ?></td>
        <td><?= task_status_tag((string) $r['status']) ?></td>
        <td class="r" style="white-space:nowrap">
          <a class="btn btn-tonal btn-sm" href="<?= e(ENTRY) ?>?p=admin_report&id=<?= (int) $r['id'] ?>">详情</a>
          <?php if ($r['status'] !== 'done'): ?>
          <form method="post" action="<?= e(ENTRY) ?>?p=admin_tasks" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <input type="hidden" name="action" value="retry">
            <button type="submit" class="btn btn-outline btn-sm">重检</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php $pages = max(1, (int) ceil($total / $size)); if ($pages > 1): ?>
  <div class="pager"><span>第 <?= $page ?> / <?= $pages ?> 页</span>
    <?php if ($page > 1): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=admin_tasks&page=<?= $page - 1 ?>&amp;status=<?= e($status) ?>">上一页</a><?php endif; ?>
    <?php if ($page < $pages): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=admin_tasks&page=<?= $page + 1 ?>&amp;status=<?= e($status) ?>">下一页</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php }

function view_admin_report(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="flex mb14"><a class="btn btn-text btn-sm" href="<?= e(ENTRY) ?>?p=admin_tasks"><svg class="i i-18"><use href="#i-back"/></svg>返回任务管理</a></div>

<div class="grid c2">
  <div class="card">
    <div class="card-head"><div><h2><?= e($t['title']) ?></h2><p>作者：<?= e($t['author_name']) ?> · 用户：<?= e((string) ($t['email'] ?? '—')) ?></p></div><?= task_status_tag((string) $t['status']) ?></div>
    <div class="set-row"><div class="txt"><b>任务编码</b></div><span class="mono small"><?= e($t['task_code']) ?></span></div>
    <div class="set-row"><div class="txt"><b>提交方式</b></div><span class="small"><?= $t['source_type'] === 'upload' ? '文档上传（' . e($t['original_filename']) . '）' : '粘贴文本' ?></span></div>
    <div class="set-row"><div class="txt"><b>字数</b></div><span class="mono small"><?= number_format((int) $t['char_count']) ?></span></div>
    <div class="set-row"><div class="txt"><b>数据授权</b></div><?= (int) $t['consent_snapshot'] === 1 ? '<span class="tag green">已同意</span>' : '<span class="tag">未同意</span>' ?></div>
    <div class="set-row"><div class="txt"><b>AIGC 疑似率</b></div><b class="mono"><?= $t['aigc_rate'] !== null ? e(number_format((float) $t['aigc_rate'], 2)) . '%' : '—' ?></b></div>
    <div class="set-row"><div class="txt"><b>PDF 报告密码</b><p class="small muted">仅管理员可见，用于解密 / 修改报告</p></div><span class="mono" id="adminReportPass"><?= e((string) ($t['report_pass'] ?? '') !== '' ? (string) $t['report_pass'] : '尚未生成') ?></span></div>
    <div class="set-row"><div class="txt"><b>创建 / 更新</b></div><span class="small mono"><?= e($t['created_at']) ?><br><?= e($t['updated_at']) ?></span></div>

    <div class="sub-block mt14">
      <b style="font-size:13.5px">人工录入结果</b>
      <p class="hint">引擎未接入或需补录时使用；录入后用户端立即可见</p>
      <form method="post" action="<?= e(ENTRY) ?>?p=admin_tasks" class="flex mt8" data-confirm="确认以该疑似率覆盖任务结果吗？">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
        <input type="hidden" name="action" value="result">
        <div class="input grow" style="height:44px"><input type="number" name="rate" step="0.01" min="0" max="100" required placeholder="0–100" aria-label="疑似率"></div>
        <button type="submit" class="btn btn-filled btn-sm" style="height:44px">录入为已完成</button>
      </form>
      <form method="post" action="<?= e(ENTRY) ?>?p=admin_tasks" class="mt8" data-confirm="确定将该任务标记为失败吗？">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
        <input type="hidden" name="action" value="fail">
        <button type="submit" class="btn btn-danger btn-sm">标记失败</button>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><div><h2>正文内容</h2><p>前 4000 字符</p></div></div>
    <div class="text-preview" style="max-height:520px"><?= e(mb_substr((string) $t['content'], 0, 4000)) ?></div>
    <?php if ($report !== null): ?>
    <div class="sub-block mt14">
      <b style="font-size:13.5px">引擎报告原文（JSON）</b>
      <div class="text-preview mt8" style="max-height:200px;font-size:12px"><?= e(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php }

function view_admin_tickets(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="chip-row mb14">
  <?php $filters = ['' => '全部', 'open' => '待回复', 'answered' => '已回复', 'closed' => '已关闭'];
  foreach ($filters as $k => $label): ?>
  <a class="chip" href="<?= e(ENTRY) ?>?p=admin_tickets<?= $k !== '' ? '&status=' . e($k) : '' ?>" aria-pressed="<?= $status === $k ? 'true' : 'false' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</div>
<div class="card" style="padding:8px 20px 14px">
  <?php if ($rows === []): ?><div class="empty">没有匹配的工单</div><?php else: ?>
  <?php foreach ($rows as $r): ?>
  <a class="row" href="<?= e(ENTRY) ?>?p=admin_ticket&id=<?= (int) $r['id'] ?>">
    <span class="ico"><svg class="i i-20"><use href="#i-ticket"/></svg></span>
    <span class="txt"><b><?= e($r['subject']) ?></b><span class="sub">#<?= (int) $r['id'] ?> · <?= e(ticket_category_name((string) $r['category'])) ?> · <?= e(mask_email((string) ($r['email'] ?? ''))) ?> · <?= e($r['updated_at']) ?></span></span>
    <?= ticket_status_tag((string) $r['status']) ?>
    <svg class="i i-18" style="color:var(--outline)"><use href="#i-chevron"/></svg>
  </a>
  <?php endforeach; ?>
  <?php $pages = max(1, (int) ceil($total / $size)); if ($pages > 1): ?>
  <div class="pager"><span>第 <?= $page ?> / <?= $pages ?> 页</span>
    <?php if ($page > 1): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=admin_tickets&page=<?= $page - 1 ?>&amp;status=<?= e($status) ?>">上一页</a><?php endif; ?>
    <?php if ($page < $pages): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=admin_tickets&page=<?= $page + 1 ?>&amp;status=<?= e($status) ?>">下一页</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php }

function view_admin_ticket(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="flex-between mb14">
  <a class="btn btn-text btn-sm" href="<?= e(ENTRY) ?>?p=admin_tickets"><svg class="i i-18"><use href="#i-back"/></svg>返回工单管理</a>
  <?php if ($ticket['status'] !== 'closed'): ?>
  <form method="post" action="<?= e(ENTRY) ?>?p=admin_ticket&id=<?= (int) $ticket['id'] ?>" data-confirm="确定关闭该工单吗？">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="close">
    <button type="submit" class="btn btn-outline btn-sm">关闭工单</button>
  </form>
  <?php endif; ?>
</div>
<?php if ($error !== ''): ?><div class="alert err"><?= e($error) ?></div><?php endif; ?>

<div class="card">
  <div class="card-head">
    <div><h2><?= e($ticket['subject']) ?></h2><p>用户：<?= e((string) ($ticket['nickname'] ?? '')) ?>（<?= e((string) ($ticket['email'] ?? '—')) ?>）· 创建于 <?= e($ticket['created_at']) ?></p></div>
    <?= ticket_status_tag((string) $ticket['status']) ?>
  </div>
  <?php foreach ($messages as $m): ?>
  <div class="msg <?= $m['sender_type'] === 'admin' ? 'admin' : '' ?>">
    <span class="avatar"><?= $m['sender_type'] === 'admin' ? '客' : e(mb_substr((string) ($ticket['nickname'] ?? '用'), 0, 1)) ?></span>
    <div class="bubble">
      <div class="who"><span><?= $m['sender_type'] === 'admin' ? '官方客服' : e((string) ($ticket['nickname'] ?? '用户')) ?></span><span class="mono"><?= e($m['created_at']) ?></span></div>
      <div class="body"><?= e($m['body']) ?></div>
    </div>
  </div>
  <?php endforeach; ?>

  <?php if ($ticket['status'] !== 'closed'): ?>
  <form method="post" action="<?= e(ENTRY) ?>?p=admin_ticket&id=<?= (int) $ticket['id'] ?>" class="mt14">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="reply">
    <textarea class="input-area" name="body" required minlength="2" maxlength="2000" style="min-height:110px" placeholder="以官方客服身份回复用户"></textarea>
    <button type="submit" class="btn btn-filled btn-sm mt8"><svg class="i i-18"><use href="#i-send"/></svg>回复用户</button>
  </form>
  <?php endif; ?>
</div>
<?php }

function view_admin_logs(array $d): void { extract($d, EXTR_SKIP); ?>
<div class="card" style="padding:8px 20px 14px">
  <?php if ($rows === []): ?><div class="empty">暂无操作记录</div><?php else: ?>
  <div class="table-wrap">
  <table class="table" style="min-width:680px">
    <colgroup><col style="width:16%"><col style="width:18%"><col style="width:18%"><col style="width:30%"><col style="width:18%"></colgroup>
    <thead><tr><th>时间</th><th>管理员</th><th>操作</th><th>对象 / 详情</th><th>IP</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="mono small"><?= e($r['created_at']) ?></td>
        <td><?= e((string) ($r['nickname'] ?? '—')) ?></td>
        <td><span class="tag blue"><?= e($r['action']) ?></span></td>
        <td class="small"><?= e($r['target']) ?><?= $r['detail'] !== '' ? ' · ' . e($r['detail']) : '' ?></td>
        <td class="mono small"><?= e($r['ip']) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php $pages = max(1, (int) ceil($total / $size)); if ($pages > 1): ?>
  <div class="pager"><span>第 <?= $page ?> / <?= $pages ?> 页</span>
    <?php if ($page > 1): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=admin_logs&page=<?= $page - 1 ?>">上一页</a><?php endif; ?>
    <?php if ($page < $pages): ?><a class="btn btn-outline btn-sm" href="<?= e(ENTRY) ?>?p=admin_logs&page=<?= $page + 1 ?>">下一页</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php }

// ================================================================
// 布局（内联 CSS / JS，CSP nonce）
// ================================================================

function layout_console(array $data, string $content, array $flashes): void
{
    $user = $data['user'];
    $active = $data['active'] ?? '';
    $title = $data['title'] ?? '';
    $subtitle = $data['subtitle'] ?? '';
    $isAdmin = $data['isAdmin'] ?? false;
    $nav = $isAdmin ? [
        ['href' => url('admin'),         'icon' => 'i-home',     'label' => '概览',     'key' => 'overview'],
        ['href' => url('admin_users'),   'icon' => 'i-users',    'label' => '用户管理', 'key' => 'users'],
        ['href' => url('admin_tasks'),   'icon' => 'i-list',     'label' => '检测任务', 'key' => 'tasks'],
        ['href' => url('admin_tickets'), 'icon' => 'i-ticket',   'label' => '工单管理', 'key' => 'tickets'],
        ['href' => url('admin_logs'),    'icon' => 'i-log',      'label' => '操作日志', 'key' => 'logs'],
    ] : [
        ['href' => url('create'),   'icon' => 'i-plus',     'label' => '创建任务', 'key' => 'create'],
        ['href' => url('tasks'),    'icon' => 'i-list',     'label' => '我的任务', 'key' => 'tasks'],
        ['href' => url('tickets'),  'icon' => 'i-ticket',   'label' => '工单系统', 'key' => 'tickets'],
        ['href' => url('settings'), 'icon' => 'i-settings', 'label' => '个人设置', 'key' => 'settings'],
    ];
    $brandHref = $isAdmin ? url('admin') : url('create');
    $brandName = $isAdmin ? 'E-AIGC' : env('APP_NAME', '文鉴检测');
    $avatarSrc = avatar_url($user);
    $avatarHtml = $avatarSrc !== ''
        ? '<img src="' . e($avatarSrc) . '" alt="">'
        : e(mb_substr($user['nickname'] !== '' ? $user['nickname'] : '用户', 0, 1));
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(Csrf::token()) ?>">
<title><?= e($title) ?> · <?= e($isAdmin ? 'E-AIGC' : env('APP_NAME', '文鉴检测')) ?></title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 48 48'%3E%3Cpath d='M24 4 40 10v13c0 9.6-6.6 16.6-16 20C14.6 39.6 8 32.6 8 23V10z' fill='none' stroke='%230b57d0' stroke-width='4.5' stroke-linejoin='round'/%3E%3Cpath d='m16.5 23.5 5.2 5.2 9.6-10.7' fill='none' stroke='%230b57d0' stroke-width='4.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
<link rel="preconnect" href="https://miaoda.feishu.cn">
<link rel="stylesheet" href="https://miaoda.feishu.cn/fonts/css2?family=Google+Sans:wght@400;500;700&amp;family=Roboto:wght@400;500&amp;family=Noto+Sans+SC:wght@400;500;700&amp;display=swap">
<style>
/* ============================================================
   通用界面规范 · 设计令牌（MD3 浅色）
   用法：复制到项目样式入口最前部；业务 CSS 只引用变量，不写新 hex。
   ============================================================ */

:root{
  /* 表面 */
  --bg:#f0f4f9;
  --surface:#ffffff;
  --surface-2:#f8fafd;
  --surface-3:#eef2f8;

  /* 主色（唯一强调色） */
  --primary:#0b57d0;
  --primary-hover:#0842a0;
  --primary-container:#d3e3fd;
  --on-primary-container:#041e49;
  --secondary-container:#c2e7ff;
  --on-secondary-container:#001d35;

  /* 语义 */
  --tertiary:#146c2e;
  --tertiary-container:#c4eed0;
  --on-tertiary-container:#072711;
  --error:#b3261e;
  --error-container:#fce8e6;
  --on-error-container:#410e0b;
  --warn:#8a5100;
  --warn-container:#ffe0a8;

  /* 文字与描边 */
  --on-surface:#1f1f1f;
  --on-surface-variant:#444746;
  --on-surface-muted:#747a80;
  --outline:#8b9199;
  --outline-variant:#dfe3e8;

  /* 辅助分类色（按业务派生，最多 5 组） */
  --purple:#6750a4;      --purple-container:#eaddff;
  --orange:#a14200;      --orange-container:#ffe0c2;
  --green:#146c2e;       --green-container:#c4eed0;
  --slate:#41464c;       --slate-container:#e3e6ea;

  /* 形状 */
  --r-1:12px; --r-2:16px; --r-3:24px; --r-4:28px; --r-pill:999px;

  /* 阴影（唯一允许的层级手段） */
  --e1:0 1px 2px rgba(32,45,66,.05), 0 1px 3px 1px rgba(32,45,66,.06);
  --e2:0 2px 6px rgba(32,45,66,.06), 0 8px 24px rgba(32,45,66,.07);
  --e3:0 12px 40px rgba(32,45,66,.16);

  /* 字体 */
  --font-sans:"Google Sans","Roboto","Noto Sans SC","PingFang SC","Microsoft YaHei",sans-serif;
}

*,*::before,*::after{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{
  margin:0;
  background:var(--bg);
  color:var(--on-surface);
  font-family:var(--font-sans);
  font-size:15px;
  line-height:1.6;
  -webkit-font-smoothing:antialiased;
}
h1,h2,h3,h4,p,ul{margin:0}
ul{padding:0;list-style:none}
button,input,select,textarea{font:inherit;color:inherit}
button{cursor:pointer;border:0;background:none}
a{color:inherit;text-decoration:none}
img{max-width:100%;display:block}

/* 数字：等宽、可对齐 */
.num{font-variant-numeric:tabular-nums;font-feature-settings:"tnum"}

/* 图标：24px 线性，stroke 1.7 */
.i{width:24px;height:24px;flex:0 0 auto;stroke:currentColor;stroke-width:1.7;fill:none;stroke-linecap:round;stroke-linejoin:round}
.i-16{width:16px;height:16px}
.i-18{width:18px;height:18px}
.i-20{width:20px;height:20px}

/* 焦点与动效 */
:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
@media (prefers-reduced-motion:reduce){
  *{animation:none!important;transition:none!important}
}

/* ---------------- 字体加载（Web 端） ----------------
<link rel="preconnect" href="https://miaoda.feishu.cn">
<link rel="stylesheet" href="https://miaoda.feishu.cn/fonts/css2?family=Google+Sans:wght@400;500;700&family=Roboto:wght@400;500&family=Noto+Sans+SC:wght@400;500;700&display=swap">
-------------------------------------------------------- */

/* ============================================================
   文鉴检测 · 业务样式（全部引用 tokens.css 变量，不新增 hex）
   ============================================================ */

/* ---------- 骨架 ---------- */
.shell{display:block}
.main{min-width:0}
.topbar{position:sticky;top:0;z-index:20;display:flex;align-items:center;gap:10px;height:64px;padding:0 16px;background:var(--bg)}
.tb-title{flex:1;min-width:0}
.tb-title h1{font-size:21px;font-weight:500;line-height:1.2}
.tb-title p{font-size:12.5px;color:var(--on-surface-muted);margin-top:2px}
.avatar{width:36px;height:36px;border-radius:50%;background:var(--primary-container);color:var(--on-primary-container);display:grid;place-items:center;font-size:14px;font-weight:500;overflow:hidden;flex:0 0 auto}
.avatar img{width:100%;height:100%;object-fit:cover}
.avatar.lg{width:72px;height:72px;font-size:26px}
.icon-btn{width:42px;height:42px;border-radius:50%;display:grid;place-items:center;color:var(--on-surface-variant)}
.icon-btn:hover{background:var(--surface-3)}

.rail{display:none}
@media (min-width:1024px){
  .shell{display:grid;grid-template-columns:284px minmax(0,1fr);gap:8px;padding:16px 20px 16px 16px;min-height:100vh}
  .shell.collapsed{grid-template-columns:88px minmax(0,1fr)}
  .rail{display:flex;flex-direction:column;gap:6px;position:sticky;top:16px;height:calc(100vh - 32px);background:var(--surface);border-radius:var(--r-4);box-shadow:var(--e2);padding:18px 12px 14px}
  .topbar{height:76px;padding:0 8px 0 14px;background:var(--bg)}
  .page{padding:0 8px 32px 14px}
  .bottomnav{display:none!important}
}
.brand{display:flex;align-items:center;gap:11px;padding:6px 10px 16px;border-bottom:1px solid var(--outline-variant);margin-bottom:12px;color:var(--primary)}
.brand svg{width:38px;height:38px;flex:0 0 auto}
.brand-name{font-size:15px;font-weight:500;color:var(--on-surface);white-space:nowrap}
.nav-label{font-size:11.5px;color:var(--on-surface-muted);padding:6px 14px 4px;white-space:nowrap}
.nav-item{display:flex;align-items:center;gap:12px;height:46px;padding:0 14px;border-radius:var(--r-pill);color:var(--on-surface-variant);font-size:14.5px;font-weight:500;white-space:nowrap}
.nav-item:hover{background:var(--surface-3)}
.nav-item[aria-current="page"]{background:var(--primary-container);color:var(--on-primary-container)}
.nav-item .badge-count{margin-left:auto;min-width:22px;height:22px;padding:0 7px;border-radius:var(--r-pill);background:var(--error-container);color:var(--on-error-container);font-size:11.5px;display:grid;place-items:center}
.rail-foot{margin-top:auto;border-top:1px solid var(--outline-variant);padding-top:12px}
.user-row{display:flex;align-items:center;gap:10px;padding:8px 6px;border-radius:var(--r-2)}
.user-row:hover{background:var(--surface-3)}
.user-row b{display:block;font-size:13.5px;font-weight:500}
.user-row span.sub{font-size:11px;color:var(--on-surface-muted)}
.collapse-btn{display:none}
@media (min-width:1024px){.collapse-btn{display:grid}}
/* 收起态 */
.shell.collapsed .brand-name,.shell.collapsed .nav-label,.shell.collapsed .nav-text,
.shell.collapsed .user-meta,.shell.collapsed .badge-count,.shell.collapsed .rail-foot .i-chevron{display:none}
.shell.collapsed .nav-item{justify-content:center;padding:0}
.shell.collapsed .brand{justify-content:center;padding:6px 0 16px}
.shell.collapsed .user-row{justify-content:center}
.shell.collapsed .collapse-btn .i{transform:rotate(180deg)}

.bottomnav{position:fixed;left:0;right:0;bottom:0;z-index:30;display:grid;background:var(--surface);border-radius:var(--r-3) var(--r-3) 0 0;box-shadow:0 -2px 18px rgba(32,45,66,.10);padding:6px 6px calc(6px + env(safe-area-inset-bottom))}
.bottomnav.n4{grid-template-columns:repeat(4,1fr)}
.bottomnav.n5{grid-template-columns:repeat(5,1fr)}
.bn-item{display:flex;flex-direction:column;align-items:center;gap:2px;padding:7px 2px;border-radius:var(--r-1);font-size:11.5px;color:var(--on-surface-variant);min-height:44px}
.bn-item[aria-current="page"]{color:var(--primary);background:rgba(11,87,208,.06)}

/* ---------- 内容 ---------- */
.page{padding:0 16px 104px;max-width:1200px}
.card{background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);padding:20px}
.card-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:14px}
.card-head h2{font-size:16.5px;font-weight:500}
.card-head p{font-size:12.5px;color:var(--on-surface-muted);margin-top:3px}
.sub-block{background:var(--surface-2);border-radius:var(--r-2);padding:16px}
.grid{display:grid;gap:14px;grid-template-columns:1fr}
@media (min-width:560px){.grid.c2,.grid.c4{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (min-width:1080px){.grid.c4{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media (min-width:820px){.grid.c3{grid-template-columns:repeat(3,minmax(0,1fr))}}
.hero{background:var(--primary-container);border-radius:var(--r-4);padding:24px;display:flex;flex-direction:column;gap:16px}
@media (min-width:760px){.hero{flex-direction:row;align-items:center;justify-content:space-between;padding:28px}}
.hero h2{font-size:18px;font-weight:500;color:var(--on-primary-container)}
.hero p{font-size:13px;color:var(--on-primary-container);margin-top:6px;max-width:460px}
.stat b{display:block;font-size:28px;font-weight:500;line-height:1.25}
.stat span{font-size:12.5px;color:var(--on-surface-muted)}

/* ---------- 按钮 / 标签 / Chip ---------- */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;height:44px;padding:0 22px;border-radius:var(--r-pill);font-size:14.5px;font-weight:500;min-width:44px}
.btn:disabled{opacity:.45;cursor:not-allowed}
.btn-filled{background:var(--primary);color:var(--surface)}
.btn-filled:hover:not(:disabled){background:var(--primary-hover)}
.btn-tonal{background:var(--primary-container);color:var(--on-primary-container)}
.btn-outline{border:1px solid var(--outline)}
.btn-danger{background:var(--error-container);color:var(--on-error-container)}
.btn-sm{height:36px;padding:0 16px;font-size:13px}
.btn-text{color:var(--primary);padding:0 14px}
.tag{display:inline-flex;align-items:center;height:25px;padding:0 10px;border-radius:var(--r-pill);font-size:11.5px;font-weight:500;background:var(--surface-3);color:var(--on-surface-variant);white-space:nowrap}
.tag.blue{background:var(--primary-container);color:var(--on-primary-container)}
.tag.green{background:var(--tertiary-container);color:var(--on-tertiary-container)}
.tag.orange{background:var(--warn-container);color:var(--warn)}
.tag.red{background:var(--error-container);color:var(--on-error-container)}
.tag.purple{background:var(--purple-container);color:var(--purple)}
.chip{display:inline-flex;align-items:center;height:34px;padding:0 14px;border-radius:var(--r-pill);border:1px solid var(--outline-variant);font-size:13px;color:var(--on-surface-variant);background:var(--surface)}
.chip[aria-pressed="true"]{background:var(--secondary-container);border-color:transparent;color:var(--on-secondary-container);font-weight:500}
.chip-row{display:flex;gap:8px;overflow-x:auto;padding-bottom:6px}

/* ---------- 表单 ---------- */
.field{margin-bottom:16px}
.field label{display:block;font-size:12px;color:var(--on-surface-variant);margin-bottom:6px;font-weight:500}
.input{display:flex;align-items:center;gap:10px;height:52px;padding:0 16px;border-radius:var(--r-2);background:var(--surface-2);border:1px solid transparent}
.input:focus-within{border-color:var(--primary);background:var(--surface)}
.input input{flex:1;min-width:0;border:0;background:none;outline:none;font-size:16px;height:100%}
.input .i{color:var(--on-surface-muted)}
textarea.input-area{width:100%;min-height:220px;padding:14px 16px;border-radius:var(--r-2);background:var(--surface-2);border:1px solid transparent;font-size:16px;line-height:1.7;resize:vertical;outline:none}
textarea.input-area:focus{border-color:var(--primary);background:var(--surface)}
select.input-sel{width:100%;height:52px;padding:0 14px;border-radius:var(--r-2);background:var(--surface-2);border:1px solid transparent;font-size:16px;outline:none}
select.input-sel:focus{border-color:var(--primary)}
.hint{font-size:12.5px;color:var(--on-surface-muted);margin-top:6px}
.hint.err{color:var(--error)}
.hint.ok{color:var(--tertiary)}
.counter{font-size:12.5px;color:var(--on-surface-muted);text-align:right;margin-top:6px}
.counter.over{color:var(--error);font-weight:500}

/* 开关 */
.switch{position:relative;display:inline-flex;align-items:center;gap:12px;min-height:44px;cursor:pointer}
.switch input{position:absolute;opacity:0;width:44px;height:44px;margin:0;cursor:pointer}
.switch .track{width:44px;height:26px;border-radius:var(--r-pill);background:var(--surface-3);border:1px solid var(--outline);transition:background .15s;flex:0 0 auto;position:relative}
.switch .track::after{content:"";position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:var(--outline);transition:.15s}
.switch input:checked + .track{background:var(--primary);border-color:var(--primary)}
.switch input:checked + .track::after{left:21px;background:var(--surface)}
.switch input:focus-visible + .track{outline:2px solid var(--primary);outline-offset:2px}

/* ---------- 列表 / 表格 ---------- */
.row{display:flex;align-items:center;gap:12px;padding:12px 0;border-bottom:1px solid var(--outline-variant)}
.row:last-child{border-bottom:0;padding-bottom:0}
.row .ico{width:36px;height:36px;border-radius:var(--r-1);background:var(--surface-3);display:grid;place-items:center;color:var(--on-surface-variant);flex:0 0 auto}
.row .txt{flex:1;min-width:0}
.row b{display:block;font-size:13.5px;font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row span.sub{font-size:11.5px;color:var(--on-surface-muted)}
.table-wrap{overflow-x:auto}
.table{width:100%;border-collapse:collapse;table-layout:fixed;font-size:13.5px;min-width:560px}
.table th{font-size:12.5px;font-weight:500;color:var(--on-surface-muted);text-align:left;padding:10px 8px;border-bottom:1px solid var(--outline-variant)}
.table td{padding:13px 8px;border-bottom:1px solid var(--outline-variant);overflow:hidden;text-overflow:ellipsis}
.table tr:last-child td{border-bottom:0}
.table .r{text-align:right}
.table td.r,.table th.r{text-align:right}
.empty{padding:36px 16px;text-align:center;color:var(--on-surface-muted);font-size:13.5px}
.empty .i{width:36px;height:36px;margin:0 auto 10px;color:var(--outline)}
.pager{display:flex;align-items:center;justify-content:flex-end;gap:8px;margin-top:14px;font-size:13px;color:var(--on-surface-muted)}

/* ---------- 上传 / 步骤 ---------- */
.dropzone{border:1.5px dashed var(--outline);border-radius:var(--r-3);background:var(--surface-2);padding:36px 20px;text-align:center;cursor:pointer;transition:border-color .15s}
.dropzone:hover,.dropzone.drag{border-color:var(--primary)}
.dropzone .i{width:36px;height:36px;margin:0 auto 10px;color:var(--primary)}
.dropzone b{display:block;font-size:14.5px;font-weight:500}
.dropzone span{font-size:12.5px;color:var(--on-surface-muted)}
.steps{display:flex;align-items:center;gap:8px;margin-bottom:18px}
.step{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--on-surface-muted)}
.step .n{width:26px;height:26px;border-radius:50%;background:var(--surface-3);display:grid;place-items:center;font-size:12.5px;font-weight:500}
.step.on{color:var(--on-primary-container);font-weight:500}
.step.on .n{background:var(--primary);color:var(--surface)}
.step.done .n{background:var(--tertiary-container);color:var(--on-tertiary-container)}
.step-line{flex:1;height:1px;background:var(--outline-variant);min-width:16px}
.mode-grid{display:grid;gap:14px;grid-template-columns:1fr}
@media (min-width:560px){.mode-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
.mode-card{border:1.5px solid var(--outline-variant);border-radius:var(--r-3);padding:20px;cursor:pointer;background:var(--surface);text-align:left}
.mode-card[aria-pressed="true"]{border-color:var(--primary);background:var(--surface-2)}
.mode-card .i{width:28px;height:28px;color:var(--primary);margin-bottom:10px}
.mode-card b{display:block;font-size:15px;font-weight:500;margin-bottom:4px}
.mode-card span{font-size:12.5px;color:var(--on-surface-muted)}

/* ---------- 报告 ---------- */
.gauge{display:flex;align-items:center;gap:20px;flex-wrap:wrap}
.gauge .val{font-size:44px;font-weight:500;line-height:1.1}
.gauge .val small{font-size:18px;font-weight:400;color:var(--on-surface-muted)}
.progress{height:8px;border-radius:var(--r-pill);background:var(--surface-3);overflow:hidden}
.progress>span{display:block;height:100%;background:var(--primary);border-radius:var(--r-pill)}
.progress.warn>span{background:var(--warn)}
.progress.risk>span{background:var(--error)}
.seg{border-radius:var(--r-2);background:var(--surface-2);padding:14px 16px;margin-bottom:10px;font-size:13.5px;line-height:1.7}
.seg .meta{display:flex;gap:8px;margin-bottom:6px;align-items:center}
.text-preview{background:var(--surface-2);border-radius:var(--r-2);padding:16px;font-size:13.5px;line-height:1.8;max-height:320px;overflow:auto;white-space:pre-wrap;word-break:break-word}
.axis-row{display:flex;gap:10px;flex-wrap:wrap;margin-top:4px}
.axis-chip{flex:1 1 150px;min-width:140px;background:var(--surface-2);border-radius:var(--r-2);padding:10px 14px}
.axis-chip .k{font-size:11.5px;color:var(--on-surface-muted)}
.axis-chip .v{font-size:19px;font-weight:600;line-height:1.35}
.axis-chip .v small{font-size:11.5px;font-weight:400;color:var(--on-surface-muted)}
.dist{display:grid;gap:8px;margin-top:8px}
.dist-row{display:grid;grid-template-columns:66px 1fr 52px;align-items:center;gap:10px;font-size:12.5px}
.dist-track{height:14px;border-radius:var(--r-pill);background:var(--surface-3);overflow:hidden}
.dist-fill{display:block;height:100%;border-radius:var(--r-pill);background:var(--primary)}
.dist-fill.warn{background:var(--warn)}
.dist-fill.risk{background:var(--error)}
.dist-num{text-align:right;font-size:12px;color:var(--on-surface-muted)}
.dist-legend{display:flex;gap:14px;flex-wrap:wrap;margin-top:12px;font-size:12px;color:var(--on-surface-muted)}
.dist-legend i{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;vertical-align:-1px}
.sent-list{max-height:560px;overflow:auto;display:grid;gap:8px;margin-top:6px;padding-right:4px}
.sent-item{border-left:4px solid var(--outline);background:var(--surface-2);border-radius:0 var(--r-2) var(--r-2) 0;padding:9px 12px;font-size:13px;line-height:1.7}
.sent-item .sm{display:flex;gap:10px;align-items:center;margin-bottom:4px;font-size:11.5px;color:var(--on-surface-muted)}
.sent-item .sp{font-weight:600}
.mono-box{background:var(--surface-2);border-radius:var(--r-2);padding:10px 14px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px;letter-spacing:.5px}


/* ---------- 工单 ---------- */
.msg{display:flex;gap:12px;margin-bottom:14px}
.msg .bubble{flex:1;min-width:0;background:var(--surface-2);border-radius:var(--r-2);padding:12px 16px}
.msg.admin .bubble{background:var(--primary-container)}
.msg .who{font-size:12px;color:var(--on-surface-muted);margin-bottom:4px;display:flex;justify-content:space-between;gap:8px}
.msg .body{font-size:13.5px;line-height:1.7;white-space:pre-wrap;word-break:break-word}

/* ---------- 认证页 ---------- */
.auth-wrap{min-height:100vh;display:grid;place-items:center;padding:24px 16px}
.auth-card{width:100%;max-width:420px;background:var(--surface);border-radius:var(--r-4);box-shadow:var(--e2);padding:32px 28px}
.auth-brand{display:flex;align-items:center;gap:12px;color:var(--primary);margin-bottom:22px}
.auth-brand svg{width:42px;height:42px}
.auth-brand b{font-size:17px;font-weight:500;color:var(--on-surface)}
.auth-card h1{font-size:21px;font-weight:500;margin-bottom:6px}
.auth-card .sub{font-size:13px;color:var(--on-surface-muted);margin-bottom:22px}
.code-row{display:flex;gap:10px}
.code-row .input{flex:1;min-width:0}

/* ---------- 提示 ---------- */
.toast{position:fixed;left:50%;bottom:96px;transform:translate(-50%,16px);background:var(--slate);color:var(--surface);font-size:13.5px;padding:12px 20px;border-radius:var(--r-pill);box-shadow:var(--e3);opacity:0;pointer-events:none;transition:.2s;z-index:80;max-width:86vw}
.toast.show{opacity:1;transform:translate(-50%,0)}
@media (min-width:1024px){.toast{bottom:32px}}
.alert{border-radius:var(--r-2);padding:12px 16px;font-size:13.5px;margin-bottom:14px;display:flex;gap:10px;align-items:flex-start}
.alert.err{background:var(--error-container);color:var(--on-error-container)}
.alert.ok{background:var(--tertiary-container);color:var(--on-tertiary-container)}
.alert.warn{background:var(--warn-container);color:var(--warn)}
.alert.info{background:var(--primary-container);color:var(--on-primary-container)}

/* ---------- 弹层 ---------- */
.modal-mask{position:fixed;inset:0;background:rgba(32,45,66,.4);z-index:60;display:none;place-items:center;padding:16px}
.modal-mask.show{display:grid}
.modal{background:var(--surface);border-radius:var(--r-4);box-shadow:var(--e3);padding:24px;width:100%;max-width:420px;max-height:86vh;overflow:auto}
.modal h3{font-size:17px;font-weight:500;margin-bottom:8px}
.modal p{font-size:13.5px;color:var(--on-surface-variant);margin-bottom:16px}
.modal-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:18px}

/* ---------- 设置行 ---------- */
.set-row{display:flex;align-items:center;gap:14px;min-height:64px;padding:10px 0;border-bottom:1px solid var(--outline-variant)}
.set-row:last-child{border-bottom:0}
.set-row .txt{flex:1;min-width:0}
.set-row b{display:block;font-size:14px;font-weight:500}
.set-row span{font-size:12px;color:var(--on-surface-muted)}

.muted{color:var(--on-surface-muted)}
.small{font-size:12.5px}
.mono{font-variant-numeric:tabular-nums;font-feature-settings:"tnum"}
.mt8{margin-top:8px}.mt14{margin-top:14px}.mt20{margin-top:20px}.mb14{margin-bottom:14px}
.flex{display:flex;align-items:center;gap:10px}
.flex-between{display:flex;align-items:center;justify-content:space-between;gap:10px}
.grow{flex:1;min-width:0}
</style>
</head>
<body>
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <symbol id="i-plus" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></symbol>
  <symbol id="i-list" viewBox="0 0 24 24"><path d="M8 6.5h12M8 12h12M8 17.5h12"/><circle cx="4.4" cy="6.5" r="1"/><circle cx="4.4" cy="12" r="1"/><circle cx="4.4" cy="17.5" r="1"/></symbol>
  <symbol id="i-ticket" viewBox="0 0 24 24"><path d="M4 8.5V6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2.5a2.5 2.5 0 0 0 0 5V18a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-4.5a2.5 2.5 0 0 0 0-5z"/><path d="M13.5 7v2M13.5 11v2M13.5 15v2"/></symbol>
  <symbol id="i-settings" viewBox="0 0 24 24"><path d="M4 7.2h16"/><path d="M4 16.8h16"/><circle cx="9.2" cy="7.2" r="2.2"/><circle cx="15" cy="16.8" r="2.2"/></symbol>
  <symbol id="i-home" viewBox="0 0 24 24"><path d="M4 10.6 12 4l8 6.6"/><path d="M6.2 9.6V20h11.6V9.6"/><path d="M9.8 20v-5.4h4.4V20"/></symbol>
  <symbol id="i-users" viewBox="0 0 24 24"><circle cx="9" cy="8.5" r="3.4"/><path d="M3.4 19.6c1.2-3.4 3.4-5.1 5.6-5.1s4.4 1.7 5.6 5.1"/><circle cx="16.8" cy="9.4" r="2.6"/><path d="M16.4 14.6c1.9.2 3.4 1.7 4.3 4.2"/></symbol>
  <symbol id="i-log" viewBox="0 0 24 24"><path d="M7 4h10a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/><path d="M9 9h6M9 12.5h6M9 16h3.5"/></symbol>
  <symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.9"/><path d="M4.6 20.2c1.5-4 4.4-6 7.4-6s5.9 2 7.4 6"/></symbol>
  <symbol id="i-chevron" viewBox="0 0 24 24"><path d="M9 5.8 15.2 12 9 18.2"/></symbol>
  <symbol id="i-collapse" viewBox="0 0 24 24"><path d="M14.5 5.8 8.3 12l6.2 6.2"/><path d="M19 4v16"/></symbol>
  <symbol id="i-check" viewBox="0 0 24 24"><path d="M4.6 12.6 9.4 17.4 19.6 6.6"/></symbol>
  <symbol id="i-clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8"/><path d="M12 7.8V12l3 1.9"/></symbol>
  <symbol id="i-upload" viewBox="0 0 24 24"><path d="M12 16V5"/><path d="M6.8 9.8 12 4.6l5.2 5.2"/><path d="M4.5 15.5V18a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-2.5"/></symbol>
  <symbol id="i-text" viewBox="0 0 24 24"><path d="M5 6.5V5h14v1.5"/><path d="M12 5v14"/><path d="M9 19h6"/></symbol>
  <symbol id="i-mail" viewBox="0 0 24 24"><rect x="3.5" y="5.5" width="17" height="13" rx="2"/><path d="m4.5 7 7.5 6 7.5-6"/></symbol>
  <symbol id="i-shield" viewBox="0 0 24 24"><path d="M12 3.5 19 6v6c0 4.4-3 7.6-7 9-4-1.4-7-4.6-7-9V6z"/><path d="m8.8 11.8 2.3 2.3 4.1-4.5"/></symbol>
  <symbol id="i-logout" viewBox="0 0 24 24"><path d="M14 4H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h7"/><path d="M10.5 12H20"/><path d="m16.5 8.5 3.5 3.5-3.5 3.5"/></symbol>
  <symbol id="i-doc" viewBox="0 0 24 24"><path d="M7 3.5h7L19 8.5V18a2.5 2.5 0 0 1-2.5 2.5h-9A2.5 2.5 0 0 1 5 18V6A2.5 2.5 0 0 1 7 3.5z"/><path d="M13.5 3.5V9H19"/><path d="M9 13h6M9 16.5h4"/></symbol>
  <symbol id="i-eye" viewBox="0 0 24 24"><path d="M3 12s3.5-6 9-6 9 6 9 6-3.5 6-9 6-9-6-9-6z"/><circle cx="12" cy="12" r="2.6"/></symbol>
  <symbol id="i-send" viewBox="0 0 24 24"><path d="M20.5 3.5 3.5 10.8l6.6 2.6 2.6 6.6z"/><path d="M20.5 3.5 10.1 13.4"/></symbol>
  <symbol id="i-edit" viewBox="0 0 24 24"><path d="M14.5 5.5 18.5 9.5"/><path d="M4.5 19.5l1-4.5 10-10 3.5 3.5-10 10z"/></symbol>
  <symbol id="i-trash" viewBox="0 0 24 24"><path d="M5 7h14"/><path d="M9.5 7V5a1.5 1.5 0 0 1 1.5-1.5h2A1.5 1.5 0 0 1 14.5 5v2"/><path d="M7 7l1 12a2 2 0 0 0 2 1.8h4A2 2 0 0 0 16 19l1-12"/></symbol>
  <symbol id="i-refresh" viewBox="0 0 24 24"><path d="M19.5 12a7.5 7.5 0 1 1-2.2-5.3"/><path d="M19.7 3.8v3.4h-3.4"/></symbol>
  <symbol id="i-download" viewBox="0 0 24 24"><path d="M12 3.8v10.4"/><path d="m7.6 10.2 4.4 4.4 4.4-4.4"/><path d="M4.5 17.4v1.6a1.4 1.4 0 0 0 1.4 1.4h12.2a1.4 1.4 0 0 0 1.4-1.4v-1.6"/></symbol>
  <symbol id="i-arrow-r" viewBox="0 0 24 24"><path d="M4 12h15.8"/><path d="M14 5.6 20.4 12 14 18.4"/></symbol>
  <symbol id="i-back" viewBox="0 0 24 24"><path d="M20 12H4.2"/><path d="M10 5.6 3.6 12l6.4 6.4"/></symbol>
  <symbol id="i-chart" viewBox="0 0 24 24"><path d="M4 20V4.2"/><path d="M4 20h16"/><path d="M7.8 17V11"/><path d="M12 17V7.4"/><path d="M16.2 17v-4.2"/></symbol>
</svg>

<div class="shell" id="shell">
  <aside class="rail">
    <a class="brand" href="<?= e($brandHref) ?>">
      <span class="brand-name"><?= e($brandName) ?></span>
    </a>
    <div class="nav-label"><?= $isAdmin ? '管理' : '功能' ?></div>
    <?php foreach ($nav as $item): ?>
    <a class="nav-item" href="<?= e($item['href']) ?>"<?= $active === $item['key'] ? ' aria-current="page"' : '' ?> title="<?= e($item['label']) ?>">
      <svg class="i i-20"><use href="#<?= e($item['icon']) ?>"/></svg><span class="nav-text"><?= e($item['label']) ?></span>
    </a>
    <?php endforeach; ?>
    <?php if ($isAdmin): ?>
    <div class="nav-label" style="margin-top:10px">切换</div>
    <a class="nav-item" href="<?= e(url('create')) ?>"><svg class="i i-20"><use href="#i-back"/></svg><span class="nav-text">返回用户端</span></a>
    <?php elseif ($user['role'] === 'admin'): ?>
    <div class="nav-label" style="margin-top:10px">切换</div>
    <a class="nav-item" href="<?= e(url('admin')) ?>"><svg class="i i-20"><use href="#i-shield"/></svg><span class="nav-text">管理后台</span></a>
    <?php endif; ?>
    <div class="rail-foot">
      <button class="icon-btn collapse-btn" id="collapseBtn" aria-label="收起或展开侧边栏" style="margin:0 auto 8px"><svg class="i i-20"><use href="#i-collapse"/></svg></button>
      <a class="user-row" href="<?= e(url('settings')) ?>">
        <span class="avatar"><?= $avatarHtml ?></span>
        <span class="user-meta grow"><b><?= e($user['nickname']) ?></b><span class="sub"><?= e(mask_email($user['email'])) ?></span></span>
        <svg class="i i-20" style="color:var(--outline)"><use href="#i-chevron"/></svg>
      </a>
    </div>
  </aside>

  <main class="main">
    <header class="topbar">
      <div class="tb-title"><h1><?= e($title) ?></h1><p><?= e($subtitle) ?></p></div>
      <a class="icon-btn" href="<?= e(url('logout')) ?>" aria-label="退出登录"><svg class="i i-20"><use href="#i-logout"/></svg></a>
      <a class="avatar" href="<?= e(url('settings')) ?>" aria-label="个人设置"><?= $avatarHtml ?></a>
    </header>
    <div class="page">
      <?php foreach ($flashes as $f): ?>
      <div class="alert <?= e($f['type']) ?>"><svg class="i i-18" style="margin-top:2px"><use href="#<?= $f['type'] === 'ok' ? 'i-check' : 'i-shield' ?>"/></svg><span><?= e($f['msg']) ?></span></div>
      <?php endforeach; ?>
      <?= $content ?>
    </div>
  </main>

  <nav class="bottomnav <?= $isAdmin ? 'n5' : 'n4' ?>" aria-label="主导航">
    <?php foreach ($nav as $item): ?>
    <a class="bn-item" href="<?= e($item['href']) ?>"<?= $active === $item['key'] ? ' aria-current="page"' : '' ?>><svg class="i"><use href="#<?= e($item['icon']) ?>"/></svg><?= e($item['label']) ?></a>
    <?php endforeach; ?>
  </nav>
</div>

<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script nonce="<?= CSP_NONCE ?>">window.__ENTRY=<?= json_encode(ENTRY, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script nonce="<?= CSP_NONCE ?>">
(function () {
  'use strict';
  // 侧边栏伸展状态
  var shell = document.getElementById('shell');
  var btn = document.getElementById('collapseBtn');
  if (shell && btn) {
    try {
      if (localStorage.getItem('rail') === 'mini') shell.classList.add('collapsed');
    } catch (e) {}
    btn.addEventListener('click', function () {
      shell.classList.toggle('collapsed');
      try {
        localStorage.setItem('rail', shell.classList.contains('collapsed') ? 'mini' : 'full');
      } catch (e) {}
    });
  }
  // Toast
  var toastEl = document.getElementById('toast'), t = null;
  window.toast = function (msg) {
    if (!toastEl) return;
    toastEl.textContent = msg;
    toastEl.classList.add('show');
    clearTimeout(t);
    t = setTimeout(function () { toastEl.classList.remove('show'); }, 2400);
  };
  // 字数统计（与后端一致：去空白后按码点计数）
  window.countChars = function (s) {
    return Array.from(String(s).replace(/\s+/g, '')).length;
  };
  // 通用 JSON POST（自动带 CSRF）
  window.postJson = function (url, data) {
    var meta = document.querySelector('meta[name="csrf-token"]');
    var body = new URLSearchParams(data);
    if (meta) body.set('_csrf', meta.getAttribute('content'));
    return fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (r) { return r.json(); });
  };
  // data-confirm：危险操作二次确认
  document.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-confirm]');
    if (f && !window.confirm(f.getAttribute('data-confirm'))) e.preventDefault();
  });
  // data-toast 演示提示
  document.addEventListener('click', function (e) {
    var x = e.target.closest('[data-toast]');
    if (x) { e.preventDefault(); window.toast(x.getAttribute('data-toast')); }
  });
})();
(function () {
  'use strict';
  var btn = document.getElementById('sendBtn');
  var hint = document.getElementById('sendHint');
  var emailEl = document.getElementById('email');
  if (!btn) return;
  var left = 0, timer = null;
  function tick() {
    if (left > 0) {
      btn.disabled = true;
      btn.textContent = left + ' 秒后重发';
      left--;
    } else {
      btn.disabled = false;
      btn.textContent = '获取验证码';
      clearInterval(timer);
    }
  }
  btn.addEventListener('click', function () {
    var email = emailEl.value.trim();
    if (!email || !emailEl.checkValidity()) {
      hint.textContent = '请先填写正确的邮箱地址';
      hint.className = 'hint err';
      emailEl.focus();
      return;
    }
    btn.disabled = true;
    window.postJson((window.__ENTRY||'index.php')+'?p=sendcode', { email: email, purpose: 'login' }).then(function (r) {
      hint.textContent = r.message || '';
      hint.className = r.code === 0 ? 'hint ok' : 'hint err';
      if (r.code === 0) {
        left = 60;
        timer = setInterval(tick, 1000);
        tick();
        document.getElementById('code').focus();
      } else {
        btn.disabled = false;
      }
    }).catch(function () {
      btn.disabled = false;
      hint.textContent = '网络异常，请稍后重试';
      hint.className = 'hint err';
    });
  });
})();
(function () {
  'use strict';
  var MAX = 30000;

  // ---------- 第一步：模式切换 ----------
  var mu = document.getElementById('modeUpload');
  var mt = document.getElementById('modeText');
  var up = document.getElementById('uploadPanel');
  var tp = document.getElementById('textPanel');
  if (mu && mt) {
    function setMode(upload) {
      mu.setAttribute('aria-pressed', upload ? 'true' : 'false');
      mt.setAttribute('aria-pressed', upload ? 'false' : 'true');
      up.style.display = upload ? '' : 'none';
      tp.style.display = upload ? 'none' : '';
    }
    mu.addEventListener('click', function () { setMode(true); });
    mt.addEventListener('click', function () { setMode(false); });
  }

  // ---------- 上传框 ----------
  var dz = document.getElementById('dropzone');
  var file = document.getElementById('docFile');
  var next = document.getElementById('uploadNext');
  var fh = document.getElementById('fileHint');
  if (dz && file) {
    function pick(f) {
      if (!f) return;
      var ext = (f.name.split('.').pop() || '').toLowerCase();
      if (['docx', 'doc', 'txt'].indexOf(ext) === -1) {
        fh.textContent = '仅支持 docx / doc / txt 文件';
        fh.className = 'hint err';
        next.disabled = true;
        return;
      }
      if (f.size > 10 * 1024 * 1024) {
        fh.textContent = '文件不能超过 10MB';
        fh.className = 'hint err';
        next.disabled = true;
        return;
      }
      var dt = new DataTransfer();
      dt.items.add(f);
      file.files = dt.files;
      document.getElementById('dzTitle').textContent = f.name;
      document.getElementById('dzSub').textContent = (f.size / 1024 / 1024).toFixed(2) + ' MB';
      fh.textContent = '已就绪，点击下一步提取正文';
      fh.className = 'hint ok';
      next.disabled = false;
    }
    dz.addEventListener('click', function () { file.click(); });
    dz.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); file.click(); } });
    file.addEventListener('change', function () { pick(file.files[0]); });
    ['dragover', 'dragenter'].forEach(function (ev) {
      dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('drag'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('drag'); });
    });
    dz.addEventListener('drop', function (e) {
      if (e.dataTransfer.files.length) pick(e.dataTransfer.files[0]);
    });
  }

  // ---------- 文本框字数 ----------
  var ta = document.getElementById('pasteText');
  var counter = document.getElementById('charCounter');
  var tn = document.getElementById('textNext');
  if (ta && counter) {
    ta.addEventListener('input', function () {
      var n = window.countChars(ta.value);
      counter.textContent = n.toLocaleString('zh-CN') + ' / 30000 字';
      var over = n > MAX;
      counter.className = over ? 'counter over' : 'counter';
      tn.disabled = over || n < 50;
      if (over) counter.textContent += '（已超出，禁止提交）';
    });
  }

  // ---------- 第二步：极验 v3 ----------
  var dataEl = document.getElementById('gt-data');
  if (dataEl && window.initGeetest) {
    var cfg = JSON.parse(dataEl.textContent);
    cfg.protocol = 'https://';
    window.initGeetest({
      gt: cfg.gt,
      challenge: cfg.challenge,
      offline: !cfg.success,
      new_captcha: cfg.new_captcha,
      product: 'embed',
      width: '100%',
      https: true
    }, function (captchaObj) {
      captchaObj.appendTo('#gt-box');
      captchaObj.onReady(function () {
        var w = document.getElementById('gt-wait');
        if (w) w.style.display = 'none';
      });
      var form = document.getElementById('finishForm');
      // 不依赖极验自己插入的隐藏域位置（移动端/全屏模式下它会挂到 body 上，导致字段没被提交），
      // 提交前主动把三个校验字段写进表单。
      form.addEventListener('submit', function (e) {
        var v = captchaObj.getValidate();
        if (!v) {
          e.preventDefault();
          window.toast('请先完成人机验证');
          return;
        }
        ['geetest_challenge', 'geetest_validate', 'geetest_seccode'].forEach(function (k) {
          var el = form.querySelector('input[name="' + k + '"]');
          if (!el) {
            el = document.createElement('input');
            el.type = 'hidden';
            el.name = k;
            form.appendChild(el);
          }
          el.value = v[k] || '';
        });
      });
    });
  }
})();
(function () {
  'use strict';
  var file = document.getElementById('avatarFile');
  var preview = document.getElementById('avatarPreview');
  var hint = document.getElementById('avatarHint');
  if (!file || !preview) return;
  preview.addEventListener('click', function () { file.click(); });
  file.addEventListener('change', function () {
    var f = file.files && file.files[0];
    if (!f) return;
    if (!/^image\/(jpeg|png|webp)$/.test(f.type)) {
      hint.textContent = '仅支持 jpg / png / webp 图片';
      hint.className = 'hint err';
      file.value = '';
      return;
    }
    if (f.size > 10 * 1024 * 1024) {
      hint.textContent = '原图不能超过 10MB';
      hint.className = 'hint err';
      file.value = '';
      return;
    }
    if (typeof window.openAvatarCropper === 'function') {
      hint.textContent = '正在打开裁剪…';
      hint.className = 'hint';
      window.openAvatarCropper(f, file);
      return;
    }
    var url = URL.createObjectURL(f);
    preview.innerHTML = '';
    var img = document.createElement('img');
    img.src = url;
    img.alt = '头像预览';
    preview.appendChild(img);
    preview.style.border = '0';
    hint.textContent = f.name;
    hint.className = 'hint ok';
  });
})();
(function () {
  'use strict';
  // 数据授权开关 → 隐藏域
  var box = document.getElementById('consentBox');
  var form = document.getElementById('consentForm');
  if (box && form) {
    form.addEventListener('submit', function () {
      form.querySelector('input[name="consent"]').value = box.checked ? '1' : '0';
    });
  }
  // 注销弹层
  var modal = document.getElementById('deleteModal');
  var open = document.getElementById('deleteOpen');
  var cancel = document.getElementById('deleteCancel');
  if (modal && open) {
    open.addEventListener('click', function () { modal.classList.add('show'); });
    cancel.addEventListener('click', function () { modal.classList.remove('show'); });
    modal.addEventListener('click', function (e) { if (e.target === modal) modal.classList.remove('show'); });
    document.getElementById('deleteForm').addEventListener('submit', function (e) {
      if (!window.confirm('最后一次确认：注销后不可恢复，确定继续吗？')) e.preventDefault();
    });
  }
  // 注销验证码
  var send = document.getElementById('delSend');
  var hint = document.getElementById('delHint');
  if (send) {
    var data = JSON.parse(document.getElementById('settings-data').textContent);
    var left = 0, timer = null;
    function tick() {
      if (left > 0) { send.disabled = true; send.textContent = left + ' 秒后重发'; left--; }
      else { send.disabled = false; send.textContent = '获取验证码'; clearInterval(timer); }
    }
    send.addEventListener('click', function () {
      send.disabled = true;
      window.postJson((window.__ENTRY||'index.php')+'?p=sendcode', { email: data.email, purpose: 'delete' }).then(function (r) {
        hint.textContent = r.message || '';
        hint.className = r.code === 0 ? 'hint ok' : 'hint err';
        if (r.code === 0) { left = 60; timer = setInterval(tick, 1000); tick(); }
        else send.disabled = false;
      }).catch(function () {
        send.disabled = false;
        hint.textContent = '网络异常，请稍后重试';
        hint.className = 'hint err';
      });
    });
  }
})();

</script>
<?php avatar_cropper_assets(); ?>
</body>
</html>
<?php
}

function layout_auth(array $data, string $content, array $flashes): void
{
    $title = $data['title'] ?? '';
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(Csrf::token()) ?>">
<title><?= e($title) ?> · <?= e(env('APP_NAME', '文鉴检测')) ?></title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 48 48'%3E%3Cpath d='M24 4 40 10v13c0 9.6-6.6 16.6-16 20C14.6 39.6 8 32.6 8 23V10z' fill='none' stroke='%230b57d0' stroke-width='4.5' stroke-linejoin='round'/%3E%3Cpath d='m16.5 23.5 5.2 5.2 9.6-10.7' fill='none' stroke='%230b57d0' stroke-width='4.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
<link rel="preconnect" href="https://miaoda.feishu.cn">
<link rel="stylesheet" href="https://miaoda.feishu.cn/fonts/css2?family=Google+Sans:wght@400;500;700&amp;family=Roboto:wght@400;500&amp;family=Noto+Sans+SC:wght@400;500;700&amp;display=swap">
<style>
/* ============================================================
   通用界面规范 · 设计令牌（MD3 浅色）
   用法：复制到项目样式入口最前部；业务 CSS 只引用变量，不写新 hex。
   ============================================================ */

:root{
  /* 表面 */
  --bg:#f0f4f9;
  --surface:#ffffff;
  --surface-2:#f8fafd;
  --surface-3:#eef2f8;

  /* 主色（唯一强调色） */
  --primary:#0b57d0;
  --primary-hover:#0842a0;
  --primary-container:#d3e3fd;
  --on-primary-container:#041e49;
  --secondary-container:#c2e7ff;
  --on-secondary-container:#001d35;

  /* 语义 */
  --tertiary:#146c2e;
  --tertiary-container:#c4eed0;
  --on-tertiary-container:#072711;
  --error:#b3261e;
  --error-container:#fce8e6;
  --on-error-container:#410e0b;
  --warn:#8a5100;
  --warn-container:#ffe0a8;

  /* 文字与描边 */
  --on-surface:#1f1f1f;
  --on-surface-variant:#444746;
  --on-surface-muted:#747a80;
  --outline:#8b9199;
  --outline-variant:#dfe3e8;

  /* 辅助分类色（按业务派生，最多 5 组） */
  --purple:#6750a4;      --purple-container:#eaddff;
  --orange:#a14200;      --orange-container:#ffe0c2;
  --green:#146c2e;       --green-container:#c4eed0;
  --slate:#41464c;       --slate-container:#e3e6ea;

  /* 形状 */
  --r-1:12px; --r-2:16px; --r-3:24px; --r-4:28px; --r-pill:999px;

  /* 阴影（唯一允许的层级手段） */
  --e1:0 1px 2px rgba(32,45,66,.05), 0 1px 3px 1px rgba(32,45,66,.06);
  --e2:0 2px 6px rgba(32,45,66,.06), 0 8px 24px rgba(32,45,66,.07);
  --e3:0 12px 40px rgba(32,45,66,.16);

  /* 字体 */
  --font-sans:"Google Sans","Roboto","Noto Sans SC","PingFang SC","Microsoft YaHei",sans-serif;
}

*,*::before,*::after{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{
  margin:0;
  background:var(--bg);
  color:var(--on-surface);
  font-family:var(--font-sans);
  font-size:15px;
  line-height:1.6;
  -webkit-font-smoothing:antialiased;
}
h1,h2,h3,h4,p,ul{margin:0}
ul{padding:0;list-style:none}
button,input,select,textarea{font:inherit;color:inherit}
button{cursor:pointer;border:0;background:none}
a{color:inherit;text-decoration:none}
img{max-width:100%;display:block}

/* 数字：等宽、可对齐 */
.num{font-variant-numeric:tabular-nums;font-feature-settings:"tnum"}

/* 图标：24px 线性，stroke 1.7 */
.i{width:24px;height:24px;flex:0 0 auto;stroke:currentColor;stroke-width:1.7;fill:none;stroke-linecap:round;stroke-linejoin:round}
.i-16{width:16px;height:16px}
.i-18{width:18px;height:18px}
.i-20{width:20px;height:20px}

/* 焦点与动效 */
:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
@media (prefers-reduced-motion:reduce){
  *{animation:none!important;transition:none!important}
}

/* ---------------- 字体加载（Web 端） ----------------
<link rel="preconnect" href="https://miaoda.feishu.cn">
<link rel="stylesheet" href="https://miaoda.feishu.cn/fonts/css2?family=Google+Sans:wght@400;500;700&family=Roboto:wght@400;500&family=Noto+Sans+SC:wght@400;500;700&display=swap">
-------------------------------------------------------- */

/* ============================================================
   文鉴检测 · 业务样式（全部引用 tokens.css 变量，不新增 hex）
   ============================================================ */

/* ---------- 骨架 ---------- */
.shell{display:block}
.main{min-width:0}
.topbar{position:sticky;top:0;z-index:20;display:flex;align-items:center;gap:10px;height:64px;padding:0 16px;background:var(--bg)}
.tb-title{flex:1;min-width:0}
.tb-title h1{font-size:21px;font-weight:500;line-height:1.2}
.tb-title p{font-size:12.5px;color:var(--on-surface-muted);margin-top:2px}
.avatar{width:36px;height:36px;border-radius:50%;background:var(--primary-container);color:var(--on-primary-container);display:grid;place-items:center;font-size:14px;font-weight:500;overflow:hidden;flex:0 0 auto}
.avatar img{width:100%;height:100%;object-fit:cover}
.avatar.lg{width:72px;height:72px;font-size:26px}
.icon-btn{width:42px;height:42px;border-radius:50%;display:grid;place-items:center;color:var(--on-surface-variant)}
.icon-btn:hover{background:var(--surface-3)}

.rail{display:none}
@media (min-width:1024px){
  .shell{display:grid;grid-template-columns:284px minmax(0,1fr);gap:8px;padding:16px 20px 16px 16px;min-height:100vh}
  .shell.collapsed{grid-template-columns:88px minmax(0,1fr)}
  .rail{display:flex;flex-direction:column;gap:6px;position:sticky;top:16px;height:calc(100vh - 32px);background:var(--surface);border-radius:var(--r-4);box-shadow:var(--e2);padding:18px 12px 14px}
  .topbar{height:76px;padding:0 8px 0 14px;background:var(--bg)}
  .page{padding:0 8px 32px 14px}
  .bottomnav{display:none!important}
}
.brand{display:flex;align-items:center;gap:11px;padding:6px 10px 16px;border-bottom:1px solid var(--outline-variant);margin-bottom:12px;color:var(--primary)}
.brand svg{width:38px;height:38px;flex:0 0 auto}
.brand-name{font-size:15px;font-weight:500;color:var(--on-surface);white-space:nowrap}
.nav-label{font-size:11.5px;color:var(--on-surface-muted);padding:6px 14px 4px;white-space:nowrap}
.nav-item{display:flex;align-items:center;gap:12px;height:46px;padding:0 14px;border-radius:var(--r-pill);color:var(--on-surface-variant);font-size:14.5px;font-weight:500;white-space:nowrap}
.nav-item:hover{background:var(--surface-3)}
.nav-item[aria-current="page"]{background:var(--primary-container);color:var(--on-primary-container)}
.nav-item .badge-count{margin-left:auto;min-width:22px;height:22px;padding:0 7px;border-radius:var(--r-pill);background:var(--error-container);color:var(--on-error-container);font-size:11.5px;display:grid;place-items:center}
.rail-foot{margin-top:auto;border-top:1px solid var(--outline-variant);padding-top:12px}
.user-row{display:flex;align-items:center;gap:10px;padding:8px 6px;border-radius:var(--r-2)}
.user-row:hover{background:var(--surface-3)}
.user-row b{display:block;font-size:13.5px;font-weight:500}
.user-row span.sub{font-size:11px;color:var(--on-surface-muted)}
.collapse-btn{display:none}
@media (min-width:1024px){.collapse-btn{display:grid}}
/* 收起态 */
.shell.collapsed .brand-name,.shell.collapsed .nav-label,.shell.collapsed .nav-text,
.shell.collapsed .user-meta,.shell.collapsed .badge-count,.shell.collapsed .rail-foot .i-chevron{display:none}
.shell.collapsed .nav-item{justify-content:center;padding:0}
.shell.collapsed .brand{justify-content:center;padding:6px 0 16px}
.shell.collapsed .user-row{justify-content:center}
.shell.collapsed .collapse-btn .i{transform:rotate(180deg)}

.bottomnav{position:fixed;left:0;right:0;bottom:0;z-index:30;display:grid;background:var(--surface);border-radius:var(--r-3) var(--r-3) 0 0;box-shadow:0 -2px 18px rgba(32,45,66,.10);padding:6px 6px calc(6px + env(safe-area-inset-bottom))}
.bottomnav.n4{grid-template-columns:repeat(4,1fr)}
.bottomnav.n5{grid-template-columns:repeat(5,1fr)}
.bn-item{display:flex;flex-direction:column;align-items:center;gap:2px;padding:7px 2px;border-radius:var(--r-1);font-size:11.5px;color:var(--on-surface-variant);min-height:44px}
.bn-item[aria-current="page"]{color:var(--primary);background:rgba(11,87,208,.06)}

/* ---------- 内容 ---------- */
.page{padding:0 16px 104px;max-width:1200px}
.card{background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);padding:20px}
.card-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:14px}
.card-head h2{font-size:16.5px;font-weight:500}
.card-head p{font-size:12.5px;color:var(--on-surface-muted);margin-top:3px}
.sub-block{background:var(--surface-2);border-radius:var(--r-2);padding:16px}
.grid{display:grid;gap:14px;grid-template-columns:1fr}
@media (min-width:560px){.grid.c2,.grid.c4{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (min-width:1080px){.grid.c4{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media (min-width:820px){.grid.c3{grid-template-columns:repeat(3,minmax(0,1fr))}}
.hero{background:var(--primary-container);border-radius:var(--r-4);padding:24px;display:flex;flex-direction:column;gap:16px}
@media (min-width:760px){.hero{flex-direction:row;align-items:center;justify-content:space-between;padding:28px}}
.hero h2{font-size:18px;font-weight:500;color:var(--on-primary-container)}
.hero p{font-size:13px;color:var(--on-primary-container);margin-top:6px;max-width:460px}
.stat b{display:block;font-size:28px;font-weight:500;line-height:1.25}
.stat span{font-size:12.5px;color:var(--on-surface-muted)}

/* ---------- 按钮 / 标签 / Chip ---------- */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;height:44px;padding:0 22px;border-radius:var(--r-pill);font-size:14.5px;font-weight:500;min-width:44px}
.btn:disabled{opacity:.45;cursor:not-allowed}
.btn-filled{background:var(--primary);color:var(--surface)}
.btn-filled:hover:not(:disabled){background:var(--primary-hover)}
.btn-tonal{background:var(--primary-container);color:var(--on-primary-container)}
.btn-outline{border:1px solid var(--outline)}
.btn-danger{background:var(--error-container);color:var(--on-error-container)}
.btn-sm{height:36px;padding:0 16px;font-size:13px}
.btn-text{color:var(--primary);padding:0 14px}
.tag{display:inline-flex;align-items:center;height:25px;padding:0 10px;border-radius:var(--r-pill);font-size:11.5px;font-weight:500;background:var(--surface-3);color:var(--on-surface-variant);white-space:nowrap}
.tag.blue{background:var(--primary-container);color:var(--on-primary-container)}
.tag.green{background:var(--tertiary-container);color:var(--on-tertiary-container)}
.tag.orange{background:var(--warn-container);color:var(--warn)}
.tag.red{background:var(--error-container);color:var(--on-error-container)}
.tag.purple{background:var(--purple-container);color:var(--purple)}
.chip{display:inline-flex;align-items:center;height:34px;padding:0 14px;border-radius:var(--r-pill);border:1px solid var(--outline-variant);font-size:13px;color:var(--on-surface-variant);background:var(--surface)}
.chip[aria-pressed="true"]{background:var(--secondary-container);border-color:transparent;color:var(--on-secondary-container);font-weight:500}
.chip-row{display:flex;gap:8px;overflow-x:auto;padding-bottom:6px}

/* ---------- 表单 ---------- */
.field{margin-bottom:16px}
.field label{display:block;font-size:12px;color:var(--on-surface-variant);margin-bottom:6px;font-weight:500}
.input{display:flex;align-items:center;gap:10px;height:52px;padding:0 16px;border-radius:var(--r-2);background:var(--surface-2);border:1px solid transparent}
.input:focus-within{border-color:var(--primary);background:var(--surface)}
.input input{flex:1;min-width:0;border:0;background:none;outline:none;font-size:16px;height:100%}
.input .i{color:var(--on-surface-muted)}
textarea.input-area{width:100%;min-height:220px;padding:14px 16px;border-radius:var(--r-2);background:var(--surface-2);border:1px solid transparent;font-size:16px;line-height:1.7;resize:vertical;outline:none}
textarea.input-area:focus{border-color:var(--primary);background:var(--surface)}
select.input-sel{width:100%;height:52px;padding:0 14px;border-radius:var(--r-2);background:var(--surface-2);border:1px solid transparent;font-size:16px;outline:none}
select.input-sel:focus{border-color:var(--primary)}
.hint{font-size:12.5px;color:var(--on-surface-muted);margin-top:6px}
.hint.err{color:var(--error)}
.hint.ok{color:var(--tertiary)}
.counter{font-size:12.5px;color:var(--on-surface-muted);text-align:right;margin-top:6px}
.counter.over{color:var(--error);font-weight:500}

/* 开关 */
.switch{position:relative;display:inline-flex;align-items:center;gap:12px;min-height:44px;cursor:pointer}
.switch input{position:absolute;opacity:0;width:44px;height:44px;margin:0;cursor:pointer}
.switch .track{width:44px;height:26px;border-radius:var(--r-pill);background:var(--surface-3);border:1px solid var(--outline);transition:background .15s;flex:0 0 auto;position:relative}
.switch .track::after{content:"";position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:var(--outline);transition:.15s}
.switch input:checked + .track{background:var(--primary);border-color:var(--primary)}
.switch input:checked + .track::after{left:21px;background:var(--surface)}
.switch input:focus-visible + .track{outline:2px solid var(--primary);outline-offset:2px}

/* ---------- 列表 / 表格 ---------- */
.row{display:flex;align-items:center;gap:12px;padding:12px 0;border-bottom:1px solid var(--outline-variant)}
.row:last-child{border-bottom:0;padding-bottom:0}
.row .ico{width:36px;height:36px;border-radius:var(--r-1);background:var(--surface-3);display:grid;place-items:center;color:var(--on-surface-variant);flex:0 0 auto}
.row .txt{flex:1;min-width:0}
.row b{display:block;font-size:13.5px;font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row span.sub{font-size:11.5px;color:var(--on-surface-muted)}
.table-wrap{overflow-x:auto}
.table{width:100%;border-collapse:collapse;table-layout:fixed;font-size:13.5px;min-width:560px}
.table th{font-size:12.5px;font-weight:500;color:var(--on-surface-muted);text-align:left;padding:10px 8px;border-bottom:1px solid var(--outline-variant)}
.table td{padding:13px 8px;border-bottom:1px solid var(--outline-variant);overflow:hidden;text-overflow:ellipsis}
.table tr:last-child td{border-bottom:0}
.table .r{text-align:right}
.table td.r,.table th.r{text-align:right}
.empty{padding:36px 16px;text-align:center;color:var(--on-surface-muted);font-size:13.5px}
.empty .i{width:36px;height:36px;margin:0 auto 10px;color:var(--outline)}
.pager{display:flex;align-items:center;justify-content:flex-end;gap:8px;margin-top:14px;font-size:13px;color:var(--on-surface-muted)}

/* ---------- 上传 / 步骤 ---------- */
.dropzone{border:1.5px dashed var(--outline);border-radius:var(--r-3);background:var(--surface-2);padding:36px 20px;text-align:center;cursor:pointer;transition:border-color .15s}
.dropzone:hover,.dropzone.drag{border-color:var(--primary)}
.dropzone .i{width:36px;height:36px;margin:0 auto 10px;color:var(--primary)}
.dropzone b{display:block;font-size:14.5px;font-weight:500}
.dropzone span{font-size:12.5px;color:var(--on-surface-muted)}
.steps{display:flex;align-items:center;gap:8px;margin-bottom:18px}
.step{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--on-surface-muted)}
.step .n{width:26px;height:26px;border-radius:50%;background:var(--surface-3);display:grid;place-items:center;font-size:12.5px;font-weight:500}
.step.on{color:var(--on-primary-container);font-weight:500}
.step.on .n{background:var(--primary);color:var(--surface)}
.step.done .n{background:var(--tertiary-container);color:var(--on-tertiary-container)}
.step-line{flex:1;height:1px;background:var(--outline-variant);min-width:16px}
.mode-grid{display:grid;gap:14px;grid-template-columns:1fr}
@media (min-width:560px){.mode-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
.mode-card{border:1.5px solid var(--outline-variant);border-radius:var(--r-3);padding:20px;cursor:pointer;background:var(--surface);text-align:left}
.mode-card[aria-pressed="true"]{border-color:var(--primary);background:var(--surface-2)}
.mode-card .i{width:28px;height:28px;color:var(--primary);margin-bottom:10px}
.mode-card b{display:block;font-size:15px;font-weight:500;margin-bottom:4px}
.mode-card span{font-size:12.5px;color:var(--on-surface-muted)}

/* ---------- 报告 ---------- */
.gauge{display:flex;align-items:center;gap:20px;flex-wrap:wrap}
.gauge .val{font-size:44px;font-weight:500;line-height:1.1}
.gauge .val small{font-size:18px;font-weight:400;color:var(--on-surface-muted)}
.progress{height:8px;border-radius:var(--r-pill);background:var(--surface-3);overflow:hidden}
.progress>span{display:block;height:100%;background:var(--primary);border-radius:var(--r-pill)}
.progress.warn>span{background:var(--warn)}
.progress.risk>span{background:var(--error)}
.seg{border-radius:var(--r-2);background:var(--surface-2);padding:14px 16px;margin-bottom:10px;font-size:13.5px;line-height:1.7}
.seg .meta{display:flex;gap:8px;margin-bottom:6px;align-items:center}
.text-preview{background:var(--surface-2);border-radius:var(--r-2);padding:16px;font-size:13.5px;line-height:1.8;max-height:320px;overflow:auto;white-space:pre-wrap;word-break:break-word}

/* ---------- 工单 ---------- */
.msg{display:flex;gap:12px;margin-bottom:14px}
.msg .bubble{flex:1;min-width:0;background:var(--surface-2);border-radius:var(--r-2);padding:12px 16px}
.msg.admin .bubble{background:var(--primary-container)}
.msg .who{font-size:12px;color:var(--on-surface-muted);margin-bottom:4px;display:flex;justify-content:space-between;gap:8px}
.msg .body{font-size:13.5px;line-height:1.7;white-space:pre-wrap;word-break:break-word}

/* ---------- 认证页 ---------- */
.auth-wrap{min-height:100vh;display:grid;place-items:center;padding:24px 16px}
.auth-card{width:100%;max-width:420px;background:var(--surface);border-radius:var(--r-4);box-shadow:var(--e2);padding:32px 28px}
.auth-brand{display:flex;align-items:center;gap:12px;color:var(--primary);margin-bottom:22px}
.auth-brand svg{width:42px;height:42px}
.auth-brand b{font-size:17px;font-weight:500;color:var(--on-surface)}
.auth-card h1{font-size:21px;font-weight:500;margin-bottom:6px}
.auth-card .sub{font-size:13px;color:var(--on-surface-muted);margin-bottom:22px}
.code-row{display:flex;gap:10px}
.code-row .input{flex:1;min-width:0}

/* ---------- 提示 ---------- */
.toast{position:fixed;left:50%;bottom:96px;transform:translate(-50%,16px);background:var(--slate);color:var(--surface);font-size:13.5px;padding:12px 20px;border-radius:var(--r-pill);box-shadow:var(--e3);opacity:0;pointer-events:none;transition:.2s;z-index:80;max-width:86vw}
.toast.show{opacity:1;transform:translate(-50%,0)}
@media (min-width:1024px){.toast{bottom:32px}}
.alert{border-radius:var(--r-2);padding:12px 16px;font-size:13.5px;margin-bottom:14px;display:flex;gap:10px;align-items:flex-start}
.alert.err{background:var(--error-container);color:var(--on-error-container)}
.alert.ok{background:var(--tertiary-container);color:var(--on-tertiary-container)}
.alert.warn{background:var(--warn-container);color:var(--warn)}
.alert.info{background:var(--primary-container);color:var(--on-primary-container)}

/* ---------- 弹层 ---------- */
.modal-mask{position:fixed;inset:0;background:rgba(32,45,66,.4);z-index:60;display:none;place-items:center;padding:16px}
.modal-mask.show{display:grid}
.modal{background:var(--surface);border-radius:var(--r-4);box-shadow:var(--e3);padding:24px;width:100%;max-width:420px;max-height:86vh;overflow:auto}
.modal h3{font-size:17px;font-weight:500;margin-bottom:8px}
.modal p{font-size:13.5px;color:var(--on-surface-variant);margin-bottom:16px}
.modal-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:18px}

/* ---------- 设置行 ---------- */
.set-row{display:flex;align-items:center;gap:14px;min-height:64px;padding:10px 0;border-bottom:1px solid var(--outline-variant)}
.set-row:last-child{border-bottom:0}
.set-row .txt{flex:1;min-width:0}
.set-row b{display:block;font-size:14px;font-weight:500}
.set-row span{font-size:12px;color:var(--on-surface-muted)}

.muted{color:var(--on-surface-muted)}
.small{font-size:12.5px}
.mono{font-variant-numeric:tabular-nums;font-feature-settings:"tnum"}
.mt8{margin-top:8px}.mt14{margin-top:14px}.mt20{margin-top:20px}.mb14{margin-bottom:14px}
.flex{display:flex;align-items:center;gap:10px}
.flex-between{display:flex;align-items:center;justify-content:space-between;gap:10px}
.grow{flex:1;min-width:0}
</style>
</head>
<body>
<div class="auth-wrap">
  <div class="auth-card">
    <div class="auth-brand">
      <b><?= e(env('APP_NAME', '文鉴检测')) ?></b>
    </div>
    <?php foreach ($flashes as $f): ?>
    <div class="alert <?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
  </div>
</div>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script nonce="<?= CSP_NONCE ?>">window.__ENTRY=<?= json_encode(ENTRY, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script nonce="<?= CSP_NONCE ?>">
(function () {
  'use strict';
  // 侧边栏伸展状态
  var shell = document.getElementById('shell');
  var btn = document.getElementById('collapseBtn');
  if (shell && btn) {
    try {
      if (localStorage.getItem('rail') === 'mini') shell.classList.add('collapsed');
    } catch (e) {}
    btn.addEventListener('click', function () {
      shell.classList.toggle('collapsed');
      try {
        localStorage.setItem('rail', shell.classList.contains('collapsed') ? 'mini' : 'full');
      } catch (e) {}
    });
  }
  // Toast
  var toastEl = document.getElementById('toast'), t = null;
  window.toast = function (msg) {
    if (!toastEl) return;
    toastEl.textContent = msg;
    toastEl.classList.add('show');
    clearTimeout(t);
    t = setTimeout(function () { toastEl.classList.remove('show'); }, 2400);
  };
  // 字数统计（与后端一致：去空白后按码点计数）
  window.countChars = function (s) {
    return Array.from(String(s).replace(/\s+/g, '')).length;
  };
  // 通用 JSON POST（自动带 CSRF）
  window.postJson = function (url, data) {
    var meta = document.querySelector('meta[name="csrf-token"]');
    var body = new URLSearchParams(data);
    if (meta) body.set('_csrf', meta.getAttribute('content'));
    return fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (r) { return r.json(); });
  };
  // data-confirm：危险操作二次确认
  document.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-confirm]');
    if (f && !window.confirm(f.getAttribute('data-confirm'))) e.preventDefault();
  });
  // data-toast 演示提示
  document.addEventListener('click', function (e) {
    var x = e.target.closest('[data-toast]');
    if (x) { e.preventDefault(); window.toast(x.getAttribute('data-toast')); }
  });
})();
(function () {
  'use strict';
  var btn = document.getElementById('sendBtn');
  var hint = document.getElementById('sendHint');
  var emailEl = document.getElementById('email');
  if (!btn) return;
  var left = 0, timer = null;
  function tick() {
    if (left > 0) {
      btn.disabled = true;
      btn.textContent = left + ' 秒后重发';
      left--;
    } else {
      btn.disabled = false;
      btn.textContent = '获取验证码';
      clearInterval(timer);
    }
  }
  btn.addEventListener('click', function () {
    var email = emailEl.value.trim();
    if (!email || !emailEl.checkValidity()) {
      hint.textContent = '请先填写正确的邮箱地址';
      hint.className = 'hint err';
      emailEl.focus();
      return;
    }
    btn.disabled = true;
    window.postJson((window.__ENTRY||'index.php')+'?p=sendcode', { email: email, purpose: 'login' }).then(function (r) {
      hint.textContent = r.message || '';
      hint.className = r.code === 0 ? 'hint ok' : 'hint err';
      if (r.code === 0) {
        left = 60;
        timer = setInterval(tick, 1000);
        tick();
        document.getElementById('code').focus();
      } else {
        btn.disabled = false;
      }
    }).catch(function () {
      btn.disabled = false;
      hint.textContent = '网络异常，请稍后重试';
      hint.className = 'hint err';
    });
  });
})();
(function () {
  'use strict';
  var MAX = 30000;

  // ---------- 第一步：模式切换 ----------
  var mu = document.getElementById('modeUpload');
  var mt = document.getElementById('modeText');
  var up = document.getElementById('uploadPanel');
  var tp = document.getElementById('textPanel');
  if (mu && mt) {
    function setMode(upload) {
      mu.setAttribute('aria-pressed', upload ? 'true' : 'false');
      mt.setAttribute('aria-pressed', upload ? 'false' : 'true');
      up.style.display = upload ? '' : 'none';
      tp.style.display = upload ? 'none' : '';
    }
    mu.addEventListener('click', function () { setMode(true); });
    mt.addEventListener('click', function () { setMode(false); });
  }

  // ---------- 上传框 ----------
  var dz = document.getElementById('dropzone');
  var file = document.getElementById('docFile');
  var next = document.getElementById('uploadNext');
  var fh = document.getElementById('fileHint');
  if (dz && file) {
    function pick(f) {
      if (!f) return;
      var ext = (f.name.split('.').pop() || '').toLowerCase();
      if (['docx', 'doc', 'txt'].indexOf(ext) === -1) {
        fh.textContent = '仅支持 docx / doc / txt 文件';
        fh.className = 'hint err';
        next.disabled = true;
        return;
      }
      if (f.size > 10 * 1024 * 1024) {
        fh.textContent = '文件不能超过 10MB';
        fh.className = 'hint err';
        next.disabled = true;
        return;
      }
      var dt = new DataTransfer();
      dt.items.add(f);
      file.files = dt.files;
      document.getElementById('dzTitle').textContent = f.name;
      document.getElementById('dzSub').textContent = (f.size / 1024 / 1024).toFixed(2) + ' MB';
      fh.textContent = '已就绪，点击下一步提取正文';
      fh.className = 'hint ok';
      next.disabled = false;
    }
    dz.addEventListener('click', function () { file.click(); });
    dz.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); file.click(); } });
    file.addEventListener('change', function () { pick(file.files[0]); });
    ['dragover', 'dragenter'].forEach(function (ev) {
      dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('drag'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('drag'); });
    });
    dz.addEventListener('drop', function (e) {
      if (e.dataTransfer.files.length) pick(e.dataTransfer.files[0]);
    });
  }

  // ---------- 文本框字数 ----------
  var ta = document.getElementById('pasteText');
  var counter = document.getElementById('charCounter');
  var tn = document.getElementById('textNext');
  if (ta && counter) {
    ta.addEventListener('input', function () {
      var n = window.countChars(ta.value);
      counter.textContent = n.toLocaleString('zh-CN') + ' / 30000 字';
      var over = n > MAX;
      counter.className = over ? 'counter over' : 'counter';
      tn.disabled = over || n < 50;
      if (over) counter.textContent += '（已超出，禁止提交）';
    });
  }

  // ---------- 第二步：极验 v3 ----------
  var dataEl = document.getElementById('gt-data');
  if (dataEl && window.initGeetest) {
    var cfg = JSON.parse(dataEl.textContent);
    cfg.protocol = 'https://';
    window.initGeetest({
      gt: cfg.gt,
      challenge: cfg.challenge,
      offline: !cfg.success,
      new_captcha: cfg.new_captcha,
      product: 'embed',
      width: '100%',
      https: true
    }, function (captchaObj) {
      captchaObj.appendTo('#gt-box');
      captchaObj.onReady(function () {
        var w = document.getElementById('gt-wait');
        if (w) w.style.display = 'none';
      });
      var form = document.getElementById('finishForm');
      // 不依赖极验自己插入的隐藏域位置（移动端/全屏模式下它会挂到 body 上，导致字段没被提交），
      // 提交前主动把三个校验字段写进表单。
      form.addEventListener('submit', function (e) {
        var v = captchaObj.getValidate();
        if (!v) {
          e.preventDefault();
          window.toast('请先完成人机验证');
          return;
        }
        ['geetest_challenge', 'geetest_validate', 'geetest_seccode'].forEach(function (k) {
          var el = form.querySelector('input[name="' + k + '"]');
          if (!el) {
            el = document.createElement('input');
            el.type = 'hidden';
            el.name = k;
            form.appendChild(el);
          }
          el.value = v[k] || '';
        });
      });
    });
  }
})();
(function () {
  'use strict';
  var file = document.getElementById('avatarFile');
  var preview = document.getElementById('avatarPreview');
  var hint = document.getElementById('avatarHint');
  if (!file || !preview) return;
  preview.addEventListener('click', function () { file.click(); });
  file.addEventListener('change', function () {
    var f = file.files && file.files[0];
    if (!f) return;
    if (!/^image\/(jpeg|png|webp)$/.test(f.type)) {
      hint.textContent = '仅支持 jpg / png / webp 图片';
      hint.className = 'hint err';
      file.value = '';
      return;
    }
    if (f.size > 10 * 1024 * 1024) {
      hint.textContent = '原图不能超过 10MB';
      hint.className = 'hint err';
      file.value = '';
      return;
    }
    if (typeof window.openAvatarCropper === 'function') {
      hint.textContent = '正在打开裁剪…';
      hint.className = 'hint';
      window.openAvatarCropper(f, file);
      return;
    }
    var url = URL.createObjectURL(f);
    preview.innerHTML = '';
    var img = document.createElement('img');
    img.src = url;
    img.alt = '头像预览';
    preview.appendChild(img);
    preview.style.border = '0';
    hint.textContent = f.name;
    hint.className = 'hint ok';
  });
})();
(function () {
  'use strict';
  // 数据授权开关 → 隐藏域
  var box = document.getElementById('consentBox');
  var form = document.getElementById('consentForm');
  if (box && form) {
    form.addEventListener('submit', function () {
      form.querySelector('input[name="consent"]').value = box.checked ? '1' : '0';
    });
  }
  // 注销弹层
  var modal = document.getElementById('deleteModal');
  var open = document.getElementById('deleteOpen');
  var cancel = document.getElementById('deleteCancel');
  if (modal && open) {
    open.addEventListener('click', function () { modal.classList.add('show'); });
    cancel.addEventListener('click', function () { modal.classList.remove('show'); });
    modal.addEventListener('click', function (e) { if (e.target === modal) modal.classList.remove('show'); });
    document.getElementById('deleteForm').addEventListener('submit', function (e) {
      if (!window.confirm('最后一次确认：注销后不可恢复，确定继续吗？')) e.preventDefault();
    });
  }
  // 注销验证码
  var send = document.getElementById('delSend');
  var hint = document.getElementById('delHint');
  if (send) {
    var data = JSON.parse(document.getElementById('settings-data').textContent);
    var left = 0, timer = null;
    function tick() {
      if (left > 0) { send.disabled = true; send.textContent = left + ' 秒后重发'; left--; }
      else { send.disabled = false; send.textContent = '获取验证码'; clearInterval(timer); }
    }
    send.addEventListener('click', function () {
      send.disabled = true;
      window.postJson((window.__ENTRY||'index.php')+'?p=sendcode', { email: data.email, purpose: 'delete' }).then(function (r) {
        hint.textContent = r.message || '';
        hint.className = r.code === 0 ? 'hint ok' : 'hint err';
        if (r.code === 0) { left = 60; timer = setInterval(tick, 1000); tick(); }
        else send.disabled = false;
      }).catch(function () {
        send.disabled = false;
        hint.textContent = '网络异常，请稍后重试';
        hint.className = 'hint err';
      });
    });
  }
})();

</script>
<?php avatar_cropper_assets(); ?>
</body>
</html>
<?php
}
// ================================================================
// CLI 维护入口（等价于独立 cron 脚本，仍在本文件内）：
//   * * * * * php8.2 /var/www/wenjian/console.php cron >> /var/www/wenjian/logs/cron.log 2>&1
// 职责：补交待检测任务 → 轮询异步结果 → 清理过期数据。
// ================================================================
if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== 'cron') {
        fwrite(STDERR, "用法：php console.php cron（入口文件名以实际为准）（队列维护，建议 crontab 每分钟执行）\n");
        exit(1);
    }
    $onlyTask = 0;
    foreach ($argv as $arg) {
        if (str_starts_with((string) $arg, '--task=')) {
            $onlyTask = (int) substr((string) $arg, 7);
        }
    }
    if (DetectApi::enabled()) {
        if ($onlyTask > 0) {
            try {
                DetectApi::submit($onlyTask);
            } catch (Throwable $e) {
                error_log('[task-submit] task#' . $onlyTask . ' ' . $e->getMessage());
            }
            echo '[' . date('Y-m-d H:i:s') . "] task #{$onlyTask} done\n";
            exit(0);
        }
        foreach (Db::select("SELECT id FROM tasks WHERE status = 'pending' ORDER BY id ASC LIMIT 20") as $row) {
            try {
                DetectApi::submit((int) $row['id']);
            } catch (Throwable $e) {
                error_log('[cron-submit] task#' . $row['id'] . ' ' . $e->getMessage());
            }
        }
        foreach (Db::select("SELECT id FROM tasks WHERE status = 'processing' AND external_id <> '' ORDER BY updated_at ASC LIMIT 50") as $row) {
            try {
                DetectApi::poll((int) $row['id']);
            } catch (Throwable $e) {
                error_log('[cron-poll] task#' . $row['id'] . ' ' . $e->getMessage());
            }
        }
    }
    Db::run('DELETE FROM email_codes WHERE expires_at < :before OR (used = 1 AND created_at < :before2)',
        ['before' => date('Y-m-d H:i:s', time() - 86400), 'before2' => date('Y-m-d H:i:s', time() - 86400)]);
    (new Throttle(Db::pdo()))->cleanup(86400);
    foreach (glob(BASE_PATH . '/uploads/tmp/*') ?: [] as $f) {
        if (is_file($f) && filemtime($f) < time() - 86400) {
            @unlink($f);
        }
    }
    echo '[' . date('Y-m-d H:i:s') . "] cron ok\n";
    exit(0);
}

// ================================================================
// 路由：?p=xxx（所有功能入口）
// ================================================================

$p = Input::enum($_GET['p'] ?? '', [
    'login', 'sendcode', 'complete', 'logout', 'avatar',
    'create', 'tasks', 'report', 'pdf', 'tickets', 'ticket', 'settings',
    'admin', 'admin_users', 'admin_tasks', 'admin_report', 'admin_tickets', 'admin_ticket', 'admin_logs',
], '') ?? '';

switch ($p) {

// ---------------------------------------------------------------- 登录 / 注册
case 'login':
    if (current_user() !== null) {
        redirect((int) current_user()['profile_completed'] === 0 ? 'complete' : 'create');
    }
    $error = '';
    $emailPrefill = '';
    if (is_post()) {
        require_post_csrf();
        $email = Input::email($_POST['email'] ?? null);
        $code = Input::str($_POST['code'] ?? null, 6);
        $emailPrefill = (string) ($_POST['email'] ?? '');
        if ($email === null || $code === null || !EmailCode::domainAllowed($email)) {
            $error = '邮箱或验证码不正确';
        } elseif (!EmailCode::verify($email, 'login', $code, client_ip())) {
            $error = '验证码错误或已过期，请重新获取';
        } else {
            $user = Db::one('SELECT id, status, profile_completed, role FROM users WHERE email = :e', ['e' => $email]);
            if ($user !== null && (int) $user['status'] === 0) {
                $error = '账号状态异常，请通过工单联系客服';
            } elseif ($user !== null && (int) $user['status'] === 2) {
                $error = '该邮箱已注销，如需使用请通过工单联系客服';
            } else {
                $now = date('Y-m-d H:i:s');
                if ($user === null) {
                    $admins = array_map('trim', explode(',', strtolower(env('ADMIN_EMAILS'))));
                    $role = in_array(strtolower($email), $admins, true) ? 'admin' : 'user';
                    $uid = Db::insert(
                        'INSERT INTO users (email, role, created_at, updated_at) VALUES (:e, :r, :now, :now2)',
                        ['e' => $email, 'r' => $role, 'now' => $now, 'now2' => $now]
                    );
                    $completed = 0;
                } else {
                    $uid = (int) $user['id'];
                    $completed = (int) $user['profile_completed'];
                }
                Auth::login($uid, true);
                redirect($completed === 0 ? 'complete' : 'create');
            }
        }
    }
    render('login', ['error' => $error, 'emailPrefill' => $emailPrefill, 'title' => '登录 / 注册'], 'auth');
    exit;

// ---------------------------------------------------------------- 发送验证码（JSON）
case 'sendcode':
    require_post_csrf();
    $email = Input::email($_POST['email'] ?? null);
    $purpose = Input::enum($_POST['purpose'] ?? 'login', ['login', 'delete'], 'login');
    if ($email === null) {
        Output::json(['code' => 422, 'message' => '邮箱格式不正确'], 422);
    }
    if ($purpose === 'delete') {
        $u = current_user();
        if ($u === null || strtolower($u['email']) !== strtolower($email)) {
            Output::json(['code' => 403, 'message' => '无权操作'], 403);
        }
    }
    [$ok, $msg] = EmailCode::send($email, $purpose, client_ip());
    Output::json(['code' => $ok ? 0 : 429, 'message' => $msg], $ok ? 200 : 429);
    exit;

// ---------------------------------------------------------------- 首次注册完善资料
case 'complete':
    $u = require_user(false);
    if ((int) $u['profile_completed'] === 1) {
        redirect('create');
    }
    $error = '';
    if (is_post()) {
        require_post_csrf();
        $nickname = Input::requiredStr($_POST['nickname'] ?? null, 20);
        $bio = Input::requiredStr($_POST['bio'] ?? null, 200);
        if ($nickname === null || mb_strlen($nickname) < 2) {
            $error = '昵称需为 2–20 个字符';
        } elseif ($bio === null || mb_strlen($bio) < 2) {
            $error = '请填写至少 2 个字的个人简介';
        } elseif (!isset($_FILES['avatar']) || (int) ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = '请上传头像（jpg / png / webp，10MB 以内）';
        } else {
            try {
                $res = Upload::store($_FILES['avatar'], BASE_PATH . '/uploads/avatars', ['jpg', 'jpeg', 'png', 'webp'], 10_485_760);
                Upload::avatarSquare(BASE_PATH . '/uploads/avatars/' . $res['name'], 512);
                Db::run(
                    'UPDATE users SET nickname = :n, bio = :b, avatar = :a, profile_completed = 1, updated_at = :now WHERE id = :id',
                    ['n' => $nickname, 'b' => $bio, 'a' => $res['name'], 'now' => date('Y-m-d H:i:s'), 'id' => (int) $u['id']]
                );
                flash('ok', '资料已完善，欢迎使用');
                redirect('create');
            } catch (UploadException $ex) {
                error_log('[avatar] ' . $ex->getMessage());
                $error = '头像不合法：仅支持 10MB 以内的 jpg / png / webp 图片';
            }
        }
    }
    render('complete', ['error' => $error, 'user' => $u, 'title' => '完善资料'], 'auth');
    exit;

// ---------------------------------------------------------------- 退出登录
case 'logout':
    Auth::logout();
    redirect('login');
    exit;

// ---------------------------------------------------------------- 头像受控输出
case 'avatar':
    $f = (string) ($_GET['f'] ?? '');
    if (preg_match('/^[0-9a-f]{32}\.(jpg|jpeg|png|webp|gif)$/', $f) !== 1) {
        header('Cache-Control: no-store');
        http_response_code(404);
        exit;
    }
    $base = realpath(BASE_PATH . '/uploads/avatars');
    $full = $base === false ? false : realpath($base . '/' . $f);
    if ($full === false || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) {
        header('Cache-Control: no-store');
        http_response_code(404);
        exit;
    }
    $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png'         => 'image/png',
        'webp'        => 'image/webp',
        'gif'         => 'image/gif',
        default       => 'application/octet-stream',
    };
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline');
    header('Cache-Control: public, max-age=86400');
    header('Content-Length: ' . (string) filesize($full));
    readfile($full);
    exit;

// ---------------------------------------------------------------- 创建任务
case 'create':
    $u = require_user();
    $error = '';
    if (is_post()) {
        require_post_csrf();
        $step = Input::enum($_POST['step'] ?? '', ['source', 'finish', 'reset'], 'source');
        if ($step === 'reset') {
            clear_draft();
            redirect('create');
        }
        if ($step === 'source') {
            $mode = Input::enum($_POST['mode'] ?? '', ['upload', 'text'], 'text');
            clear_draft();
            if ($mode === 'upload') {
                try {
                    $res = Upload::store($_FILES['doc'] ?? [], BASE_PATH . '/uploads/tmp', ['docx', 'doc', 'txt'], 10_485_760);
                    [$text, $err] = TextExtract::extract($res['path'], pathinfo($res['name'], PATHINFO_EXTENSION));
                    if ($err !== '') {
                        @unlink($res['path']);
                        $error = $err;
                    } else {
                        $chars = TextExtract::countChars($text);
                        if ($chars > TextExtract::MAX_CHARS) {
                            @unlink($res['path']);
                            $error = '文档共 ' . number_format($chars) . ' 字，超过 30000 字上限，请精简后再试';
                        } elseif ($chars < 50) {
                            @unlink($res['path']);
                            $error = '有效内容不足 50 字，无法检测';
                        } else {
                            $_SESSION['draft'] = [
                                'source' => 'upload', 'text' => $text, 'chars' => $chars,
                                'file' => $res['name'], 'orig' => mb_substr((string) ($_FILES['doc']['name'] ?? ''), 0, 200),
                            ];
                            redirect('create');
                        }
                    }
                } catch (UploadException $ex) {
                    error_log('[task-upload] ' . $ex->getMessage());
                    $error = '上传失败：' . $ex->getMessage();
                }
            } else {
                $text = Input::str($_POST['text'] ?? null, 200000, false);
                if ($text === null || trim($text) === '') {
                    $error = '请粘贴需要检测的文本';
                } else {
                    $chars = TextExtract::countChars($text);
                    if ($chars > TextExtract::MAX_CHARS) {
                        $error = '文本共 ' . number_format($chars) . ' 字，超过 30000 字上限';
                    } elseif ($chars < 50) {
                        $error = '有效内容不足 50 字，无法检测';
                    } else {
                        $_SESSION['draft'] = ['source' => 'text', 'text' => trim($text), 'chars' => $chars, 'file' => '', 'orig' => ''];
                        redirect('create');
                    }
                }
            }
        }
        if ($step === 'finish') {
            $draft = $_SESSION['draft'] ?? null;
            $title = Input::requiredStr($_POST['title'] ?? null, 120);
            $author = Input::requiredStr($_POST['author'] ?? null, 60);
            $challenge = Input::str($_POST['geetest_challenge'] ?? null, 200);
            $validate = Input::str($_POST['geetest_validate'] ?? null, 200);
            $seccode = Input::str($_POST['geetest_seccode'] ?? null, 200);
            if (!is_array($draft)) {
                redirect('create');
            } elseif ($title === null || $author === null) {
                $error = '请填写论文标题与作者姓名';
            } elseif ($challenge === null || $validate === null || $seccode === null
                || !Geetest::validate($challenge, $validate, $seccode)) {
                $error = '人机验证未通过，请重新完成验证';
            } else {
                $now = date('Y-m-d H:i:s');
                $code = 'WJ' . date('ymd') . strtoupper(bin2hex(random_bytes(5)));
                $storedFile = '';
                if ($draft['source'] === 'upload' && $draft['file'] !== '') {
                    $src = BASE_PATH . '/uploads/tmp/' . basename((string) $draft['file']);
                    if (is_file($src)) {
                        rename($src, BASE_PATH . '/uploads/tasks/' . basename((string) $draft['file']));
                        $storedFile = basename((string) $draft['file']);
                    }
                }
                $taskId = Db::insert(
                    'INSERT INTO tasks (task_code, user_id, title, author_name, source_type, original_filename, stored_file, content, char_count, status, consent_snapshot, created_at, updated_at)
                     VALUES (:code, :uid, :title, :author, :src, :orig, :file, :content, :chars, :status, :consent, :now, :now2)',
                    [
                        'code' => $code, 'uid' => (int) $u['id'], 'title' => $title, 'author' => $author,
                        'src' => $draft['source'], 'orig' => (string) $draft['orig'], 'file' => $storedFile,
                        'content' => (string) $draft['text'], 'chars' => (int) $draft['chars'],
                        'status' => 'pending', 'consent' => (int) $u['data_consent'], 'now' => $now, 'now2' => $now,
                    ]
                );
                unset($_SESSION['draft']);
                // 流程优化：先把 302 响应推给浏览器，再在本次请求内继续跑检测（不阻塞用户）
                flash('ok', '任务 ' . $code . ' 已提交，正在检测，本页会自动刷新');
                header('Location: ' . url('report', ['id' => $taskId]), true, 302);
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                    @set_time_limit(600);
                    @ignore_user_abort(true);
                    try {
                        DetectApi::submit((int) $taskId);
                    } catch (Throwable $ex) {
                        error_log('[detect-inline] ' . $ex->getMessage());
                    }
                }
                exit;
            }
        }
    }
    $draft = $_SESSION['draft'] ?? null;
    $stepNo = is_array($draft) ? 2 : 1;
    $gtInit = null;
    if ($stepNo === 2) {
        $gtInit = Geetest::register();
        Geetest::remember($gtInit);
    }
    render('create', [
        'user' => $u, 'error' => $error, 'draft' => $draft, 'stepNo' => $stepNo, 'gtInit' => $gtInit,
        'title' => '创建任务', 'subtitle' => '上传文档或粘贴文本，发起 AIGC 疑似率检测', 'active' => 'create',
    ]);
    exit;

// ---------------------------------------------------------------- 我的任务
case 'tasks':
    $u = require_user();
    [$page, $size, $offset] = pager();
    $q = Input::str($_GET['q'] ?? '', 60);
    $where = 'user_id = :uid';
    $params = ['uid' => (int) $u['id']];
    if ($q !== null && $q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where .= ' AND (title LIKE :q OR task_code LIKE :q2)';
        $params['q'] = $like;
        $params['q2'] = $like;
    }
    $total = (int) Db::value("SELECT COUNT(*) FROM tasks WHERE {$where}", $params);
    $rows = Db::select(
        "SELECT id, task_code, title, status, aigc_rate, char_count, created_at FROM tasks WHERE {$where} ORDER BY id DESC LIMIT {$size} OFFSET {$offset}",
        $params
    );
    render('tasks', [
        'user' => $u, 'rows' => $rows, 'total' => $total, 'page' => $page, 'size' => $size, 'q' => (string) $q,
        'title' => '我的任务', 'subtitle' => '共 ' . number_format($total) . ' 个检测任务', 'active' => 'tasks',
    ]);
    exit;

// ---------------------------------------------------------------- 检测报告
case 'report':
    $u = require_user();
    $id = Input::id($_GET['id'] ?? null);
    if ($id === null) {
        redirect('tasks');
    }
    $t = Db::one(
        'SELECT id, task_code, title, author_name, source_type, original_filename, char_count, status, aigc_rate, report_json, report_pass, fail_reason, content, created_at, updated_at
         FROM tasks WHERE id = :id AND user_id = :uid',
        ['id' => $id, 'uid' => (int) $u['id']]
    );
    if ($t === null) {
        http_response_code(404);
        exit('任务不存在');
    }
    $report = null;
    if (is_string($t['report_json']) && $t['report_json'] !== '') {
        $decoded = json_decode($t['report_json'], true, 32);
        if (is_array($decoded)) {
            $report = $decoded;
        }
    }
    $segments = [];
    if ($report !== null && isset($report['segments']) && is_array($report['segments'])) {
        foreach (array_slice($report['segments'], 0, 200) as $s) {
            if (is_array($s) && isset($s['text'])) {
                $segments[] = [
                    'text' => mb_substr((string) $s['text'], 0, 1000),
                    'rate' => isset($s['rate']) ? max(0, min(100, (float) $s['rate'])) : null,
                    'label' => isset($s['label']) ? mb_substr((string) $s['label'], 0, 40) : '',
                ];
            }
        }
    }
    $sentences = [];
    $dist = null;
    $axes = null;
    if (is_array($report)) {
        if (isset($report['sentences']) && is_array($report['sentences'])) {
            foreach (array_slice($report['sentences'], 0, 600) as $i => $sn) {
                if (!is_array($sn)) {
                    continue;
                }
                $sp = isset($sn['p']) ? max(0.0, min(100.0, (float) $sn['p'])) : 0.0;
                $sentences[] = [
                    'seq' => (int) ($sn['seq'] ?? ($i + 1)),
                    'text' => mb_substr((string) ($sn['text'] ?? ''), 0, 600),
                    'p' => $sp,
                    'band' => mb_substr((string) ($sn['band'] ?? ''), 0, 4),
                    'ppl' => isset($sn['ppl']) ? (float) $sn['ppl'] : null,
                ];
            }
        }
        if (isset($report['distribution']) && is_array($report['distribution'])) {
            $buckets = [];
            foreach (($report['distribution']['buckets'] ?? []) as $b) {
                if (!is_array($b)) {
                    continue;
                }
                $buckets[] = [
                    'range' => mb_substr((string) ($b['range'] ?? ''), 0, 12),
                    'count' => max(0, (int) ($b['count'] ?? 0)),
                ];
            }
            $dist = [
                'buckets' => $buckets,
                'total' => (int) ($report['distribution']['total'] ?? count($sentences)),
                'mean' => (float) ($report['distribution']['mean'] ?? 0.0),
                'high' => (int) ($report['distribution']['high'] ?? 0),
                'mid' => (int) ($report['distribution']['mid'] ?? 0),
                'low' => (int) ($report['distribution']['low'] ?? 0),
                'high_ratio' => (float) ($report['distribution']['high_ratio'] ?? 0.0),
            ];
        }
        $docMeta = is_array($report['document'] ?? null) ? $report['document'] : [];
        $axes = [
            'a' => isset($docMeta['axis_a']) ? (float) $docMeta['axis_a'] : null,
            'b' => isset($docMeta['axis_b_learned']) && $docMeta['axis_b_learned'] !== null ? (float) $docMeta['axis_b_learned'] : (isset($docMeta['axis_b']) ? (float) $docMeta['axis_b'] : null),
            'p' => isset($docMeta['axis_ppl']) && $docMeta['axis_ppl'] !== null ? (float) $docMeta['axis_ppl'] : null,
            'confidence' => isset($docMeta['confidence']) ? (float) $docMeta['confidence'] : null,
        ];
    }
    render('report', [
        'user' => $u, 't' => $t, 'report' => $report, 'segments' => $segments,
        'sentences' => $sentences, 'dist' => $dist, 'axes' => $axes,
        'title' => '检测报告', 'subtitle' => $t['task_code'], 'active' => 'tasks',
    ]);
    exit;

// ---------------------------------------------------------------- 加密 PDF 报告下载
case 'pdf':
    $u = require_user();
    $id = Input::id($_GET['id'] ?? null);
    if ($id === null) {
        redirect('tasks');
    }
    $t = Db::one(
        'SELECT id, task_code, title, author_name, status, aigc_rate, report_json, report_pass, content, created_at FROM tasks WHERE id = :id AND user_id = :uid',
        ['id' => $id, 'uid' => (int) $u['id']]
    );
    if ($t === null) {
        http_response_code(404);
        exit('任务不存在');
    }
    if ($t['status'] !== 'done' || !is_string($t['report_json']) || $t['report_json'] === '') {
        flash('err', '该任务还没有可下载的报告');
        redirect('report', ['id' => $id]);
    }
    $rep = json_decode((string) $t['report_json'], true, 32);
    if (!is_array($rep)) {
        flash('err', '报告数据损坏，请联系客服');
        redirect('report', ['id' => $id]);
    }
    $pass = (string) ($t['report_pass'] ?? '');
    if ($pass === '') {
        $pass = strtoupper(bin2hex(random_bytes(4)));
        Db::run('UPDATE tasks SET report_pass = :p, updated_at = :now WHERE id = :id', ['p' => $pass, 'now' => date('Y-m-d H:i:s'), 'id' => $id]);
    }
    $cacheDir = BASE_PATH . '/uploads/reports';
    $cacheFile = $cacheDir . '/' . preg_replace('/[^A-Za-z0-9]/', '', (string) $t['task_code']) . '-' . md5((string) $t['report_json'] . '|' . $pass) . '.pdf';
    $pdf = null;
    if (is_file($cacheFile) && filesize($cacheFile) > 1000) {
        $pdf = file_get_contents($cacheFile);
    }
    if ($pdf === null) {
        $pdf = DetectApi::reportPdf([
        'task_code' => (string) $t['task_code'],
        'title'     => (string) $t['title'],
        'author'    => (string) $t['author_name'],
        'report'    => $rep,
        'text'      => (string) ($t['content'] ?? ''),
        'submitted_at' => (string) ($t['created_at'] ?? ''),
        'password'  => $pass,
    ]);
    }
    if ($pdf === null) {
        flash('err', '报告生成失败，请稍后重试或提交工单');
        redirect('report', ['id' => $id]);
    }
    if (!is_file($cacheFile)) {
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0750, true);
        }
        @file_put_contents($cacheFile, $pdf, LOCK_EX);
    }
    $name = 'E-AIGC-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $t['task_code']) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . (string) strlen($pdf));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;

// ---------------------------------------------------------------- 工单系统
case 'tickets':
    $u = require_user();
    $error = '';
    if (is_post()) {
        require_post_csrf();
        $throttle = new Throttle(Db::pdo());
        if ($throttle->isBlocked('ticket_create', (string) $u['id'], client_ip(), 5, 30, 3600)) {
            $error = '创建工单过于频繁，请稍后再试';
        } else {
            $subject = Input::requiredStr($_POST['subject'] ?? null, 100);
            $category = Input::enum($_POST['category'] ?? 'other', ['account', 'task', 'report', 'other'], 'other');
            $body = Input::requiredStr($_POST['body'] ?? null, 2000);
            if ($subject === null || $body === null || mb_strlen($body) < 5) {
                $error = '请填写工单标题与不少于 5 个字的问题描述';
            } else {
                $throttle->record('ticket_create', (string) $u['id'], client_ip());
                $now = date('Y-m-d H:i:s');
                $tid = Db::tx(function () use ($u, $subject, $category, $body, $now): int {
                    $tid = Db::insert(
                        'INSERT INTO tickets (user_id, subject, category, status, created_at, updated_at) VALUES (:uid, :s, :c, :st, :now, :now2)',
                        ['uid' => (int) $u['id'], 's' => $subject, 'c' => $category, 'st' => 'open', 'now' => $now, 'now2' => $now]
                    );
                    Db::run(
                        'INSERT INTO ticket_messages (ticket_id, sender_type, sender_id, body, created_at) VALUES (:t, :st, :sid, :b, :now)',
                        ['t' => $tid, 'st' => 'user', 'sid' => (int) $u['id'], 'b' => $body, 'now' => $now]
                    );
                    return $tid;
                });
                flash('ok', '工单已提交，客服回复后会显示在工单详情中');
                redirect('ticket', ['id' => $tid]);
            }
        }
    }
    [$page, $size, $offset] = pager();
    $total = (int) Db::value('SELECT COUNT(*) FROM tickets WHERE user_id = :uid', ['uid' => (int) $u['id']]);
    $rows = Db::select(
        "SELECT id, subject, category, status, created_at, updated_at FROM tickets WHERE user_id = :uid ORDER BY id DESC LIMIT {$size} OFFSET {$offset}",
        ['uid' => (int) $u['id']]
    );
    render('tickets', [
        'user' => $u, 'rows' => $rows, 'total' => $total, 'page' => $page, 'size' => $size, 'error' => $error,
        'title' => '工单系统', 'subtitle' => '创建工单或查看客服回复', 'active' => 'tickets',
    ]);
    exit;

// ---------------------------------------------------------------- 工单详情
case 'ticket':
    $u = require_user();
    $id = Input::id($_GET['id'] ?? ($_POST['id'] ?? null));
    if ($id === null) {
        redirect('tickets');
    }
    $ticket = Db::one('SELECT id, subject, category, status, created_at FROM tickets WHERE id = :id AND user_id = :uid', ['id' => $id, 'uid' => (int) $u['id']]);
    if ($ticket === null) {
        http_response_code(404);
        exit('工单不存在');
    }
    $error = '';
    if (is_post()) {
        require_post_csrf();
        $action = Input::enum($_POST['action'] ?? '', ['reply', 'close'], 'reply');
        if ($ticket['status'] === 'closed') {
            $error = '工单已关闭，不能再操作';
        } elseif ($action === 'close') {
            Db::run('UPDATE tickets SET status = :s, updated_at = :now WHERE id = :id AND user_id = :uid', ['s' => 'closed', 'now' => date('Y-m-d H:i:s'), 'id' => $id, 'uid' => (int) $u['id']]);
            flash('ok', '工单已关闭');
            redirect('ticket', ['id' => $id]);
        } else {
            $body = Input::requiredStr($_POST['body'] ?? null, 2000);
            if ($body === null || mb_strlen($body) < 2) {
                $error = '回复内容至少 2 个字';
            } else {
                $now = date('Y-m-d H:i:s');
                Db::tx(function () use ($id, $u, $body, $now): void {
                    Db::run(
                        'INSERT INTO ticket_messages (ticket_id, sender_type, sender_id, body, created_at) VALUES (:t, :st, :sid, :b, :now)',
                        ['t' => $id, 'st' => 'user', 'sid' => (int) $u['id'], 'b' => $body, 'now' => $now]
                    );
                    Db::run('UPDATE tickets SET status = :s, updated_at = :now WHERE id = :id AND user_id = :uid', ['s' => 'open', 'now' => $now, 'id' => $id, 'uid' => (int) $u['id']]);
                });
                redirect('ticket', ['id' => $id]);
            }
        }
    }
    $messages = Db::select('SELECT sender_type, body, created_at FROM ticket_messages WHERE ticket_id = :t ORDER BY id ASC LIMIT 500', ['t' => $id]);
    render('ticket', [
        'user' => $u, 'ticket' => $ticket, 'messages' => $messages, 'error' => $error,
        'title' => '工单详情', 'subtitle' => '#' . $ticket['id'] . ' · ' . ticket_category_name((string) $ticket['category']), 'active' => 'tickets',
    ]);
    exit;

// ---------------------------------------------------------------- 个人设置
case 'settings':
    $u = require_user();
    $error = '';
    if (is_post()) {
        require_post_csrf();
        $action = Input::enum($_POST['action'] ?? '', ['profile', 'consent', 'delete'], 'profile');
        $now = date('Y-m-d H:i:s');
        if ($action === 'profile') {
            $nickname = Input::requiredStr($_POST['nickname'] ?? null, 20);
            $bio = Input::requiredStr($_POST['bio'] ?? null, 200);
            if ($nickname === null || mb_strlen($nickname) < 2 || $bio === null || mb_strlen($bio) < 2) {
                $error = '昵称需 2–20 字符，简介需 2–200 字符';
            } else {
                $avatarName = (string) $u['avatar'];
                if (isset($_FILES['avatar']) && (int) ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    try {
                        $res = Upload::store($_FILES['avatar'], BASE_PATH . '/uploads/avatars', ['jpg', 'jpeg', 'png', 'webp'], 10_485_760);
                Upload::avatarSquare(BASE_PATH . '/uploads/avatars/' . $res['name'], 512);
                        $avatarName = $res['name'];
                    } catch (UploadException $ex) {
                        error_log('[avatar] ' . $ex->getMessage());
                        $error = '头像不合法：仅支持 10MB 以内的 jpg / png / webp 图片';
                    }
                }
                if ($error === '') {
                    Db::run('UPDATE users SET nickname = :n, bio = :b, avatar = :a, updated_at = :now WHERE id = :id',
                        ['n' => $nickname, 'b' => $bio, 'a' => $avatarName, 'now' => $now, 'id' => (int) $u['id']]);
                    if ($avatarName !== (string) $u['avatar'] && (string) $u['avatar'] !== '') {
                        @unlink(BASE_PATH . '/uploads/avatars/' . basename((string) $u['avatar']));
                    }
                    flash('ok', '个人资料已更新');
                    redirect('settings');
                }
            }
        } elseif ($action === 'consent') {
            $consent = Input::bool($_POST['consent'] ?? '0') ?? false;
            Db::run('UPDATE users SET data_consent = :c, updated_at = :now WHERE id = :id',
                ['c' => $consent ? 1 : 0, 'now' => $now, 'id' => (int) $u['id']]);
            flash('ok', $consent ? '已同意将检测任务数据用于改进算法，感谢支持' : '已撤回数据使用授权，此后创建的任务不再用于算法改进');
            redirect('settings');
        } elseif ($action === 'delete') {
            $code = Input::str($_POST['code'] ?? null, 6);
            if ($code === null || !EmailCode::verify((string) $u['email'], 'delete', $code, client_ip())) {
                $error = '验证码错误或已过期，注销未执行';
            } else {
                Db::tx(function () use ($u, $now): void {
                    $placeholder = 'deleted_' . (int) $u['id'] . '_' . bin2hex(random_bytes(6)) . '@deleted.invalid';
                    Db::run(
                        'UPDATE users SET email = :e, nickname = :n, bio = :b, avatar = :a, status = 2, data_consent = 0, updated_at = :now WHERE id = :id',
                        ['e' => $placeholder, 'n' => '已注销用户', 'b' => '', 'a' => '', 'now' => $now, 'id' => (int) $u['id']]
                    );
                    Db::run('DELETE FROM email_codes WHERE email = :e', ['e' => (string) $u['email']]);
                });
                if ((string) $u['avatar'] !== '') {
                    @unlink(BASE_PATH . '/uploads/avatars/' . basename((string) $u['avatar']));
                }
                Auth::logout();
                redirect('login');
            }
        }
    }
    render('settings', [
        'user' => $u, 'error' => $error,
        'title' => '个人设置', 'subtitle' => '管理头像、简介、数据授权与账号', 'active' => 'settings',
    ]);
    exit;

// ---------------------------------------------------------------- 后台：概览
case 'admin':
    $u = require_admin();
    $stats = [
        'users'   => (int) Db::value('SELECT COUNT(*) FROM users WHERE status = 1'),
        'tasks'   => (int) Db::value('SELECT COUNT(*) FROM tasks'),
        'pending' => (int) Db::value("SELECT COUNT(*) FROM tasks WHERE status IN ('pending','processing')"),
        'tickets' => (int) Db::value("SELECT COUNT(*) FROM tickets WHERE status = 'open'"),
    ];
    $recentTasks = Db::select('SELECT t.id, t.task_code, t.title, t.status, t.aigc_rate, t.created_at, u.email FROM tasks t LEFT JOIN users u ON u.id = t.user_id ORDER BY t.id DESC LIMIT 6');
    $recentTickets = Db::select('SELECT t.id, t.subject, t.status, t.updated_at, u.email FROM tickets t LEFT JOIN users u ON u.id = t.user_id ORDER BY t.updated_at DESC LIMIT 6');
    render('admin_index', [
        'user' => $u, 'stats' => $stats, 'recentTasks' => $recentTasks, 'recentTickets' => $recentTickets,
        'title' => '管理概览', 'subtitle' => '平台运行状况', 'active' => 'overview', 'isAdmin' => true,
    ]);
    exit;

// ---------------------------------------------------------------- 后台：用户管理
case 'admin_users':
    $u = require_admin();
    if (is_post()) {
        require_post_csrf();
        $targetId = Input::id($_POST['id'] ?? null);
        $action = Input::enum($_POST['action'] ?? '', ['disable', 'enable'], 'disable');
        if ($targetId === null || $targetId === (int) $u['id']) {
            flash('err', '不能操作自己的账号');
            redirect('admin_users');
        }
        $target = Db::one('SELECT id, email, role, status FROM users WHERE id = :id', ['id' => $targetId]);
        if ($target === null || $target['role'] === 'admin') {
            flash('err', '目标用户不存在或为管理员，禁止操作');
            redirect('admin_users');
        }
        $newStatus = $action === 'disable' ? 0 : 1;
        Db::run('UPDATE users SET status = :s, updated_at = :now WHERE id = :id AND role = :r',
            ['s' => $newStatus, 'now' => date('Y-m-d H:i:s'), 'id' => $targetId, 'r' => 'user']);
        admin_log((int) $u['id'], 'user.' . $action, 'user#' . $targetId, mask_email((string) $target['email']));
        flash('ok', $action === 'disable' ? '已禁用该用户' : '已恢复该用户');
        redirect('admin_users');
    }
    [$page, $size, $offset] = pager();
    $q = Input::str($_GET['q'] ?? '', 60);
    $where = '1 = 1';
    $params = [];
    if ($q !== null && $q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where .= ' AND (email LIKE :q OR nickname LIKE :q2)';
        $params['q'] = $like;
        $params['q2'] = $like;
    }
    $total = (int) Db::value("SELECT COUNT(*) FROM users WHERE {$where}", $params);
    $rows = Db::select(
        "SELECT id, email, nickname, role, status, data_consent, created_at,
                (SELECT COUNT(*) FROM tasks t WHERE t.user_id = users.id) AS task_count
         FROM users WHERE {$where} ORDER BY id DESC LIMIT {$size} OFFSET {$offset}",
        $params
    );
    render('admin_users', [
        'user' => $u, 'rows' => $rows, 'total' => $total, 'page' => $page, 'size' => $size, 'q' => (string) $q,
        'title' => '用户管理', 'subtitle' => '共 ' . number_format($total) . ' 个账号', 'active' => 'users', 'isAdmin' => true,
    ]);
    exit;

// ---------------------------------------------------------------- 后台：任务管理
case 'admin_tasks':
    $u = require_admin();
    if (is_post()) {
        require_post_csrf();
        $id = Input::id($_POST['id'] ?? null);
        $action = Input::enum($_POST['action'] ?? '', ['result', 'retry', 'fail'], 'result');
        $task = $id === null ? null : Db::one('SELECT id, task_code, status FROM tasks WHERE id = :id', ['id' => $id]);
        if ($task === null) {
            flash('err', '任务不存在');
            redirect('admin_tasks');
        }
        if ($action === 'result') {
            $rateRaw = Input::str($_POST['rate'] ?? null, 8);
            $rate = $rateRaw !== null && is_numeric($rateRaw) ? (float) $rateRaw : null;
            if ($rate === null || $rate < 0 || $rate > 100) {
                flash('err', '疑似率必须为 0–100 之间的数字');
            } else {
                DetectApi::finish((int) $task['id'], $rate, null);
                admin_log((int) $u['id'], 'task.result', (string) $task['task_code'], 'rate=' . number_format($rate, 2));
                flash('ok', '结果已录入');
            }
        } elseif ($action === 'retry') {
            Db::run("UPDATE tasks SET status = 'pending', fail_reason = '', updated_at = :now WHERE id = :id", ['now' => date('Y-m-d H:i:s'), 'id' => $id]);
            try {
                DetectApi::submit((int) $id);
            } catch (Throwable $ex) {
                error_log('[admin-retry] ' . $ex->getMessage());
            }
            admin_log((int) $u['id'], 'task.retry', (string) $task['task_code']);
            flash('ok', DetectApi::enabled() ? '已重新提交检测' : '已重置为排队状态（引擎接口未配置）');
        } else {
            Db::run("UPDATE tasks SET status = 'failed', fail_reason = :r, updated_at = :now WHERE id = :id", ['r' => '管理员标记失败', 'now' => date('Y-m-d H:i:s'), 'id' => $id]);
            admin_log((int) $u['id'], 'task.fail', (string) $task['task_code']);
            flash('ok', '已标记为失败');
        }
        redirect('admin_tasks');
    }
    [$page, $size, $offset] = pager();
    $status = Input::enum($_GET['status'] ?? '', ['pending', 'processing', 'done', 'failed', ''], '');
    $where = '1 = 1';
    $params = [];
    if ($status !== null && $status !== '') {
        $where .= ' AND t.status = :st';
        $params['st'] = $status;
    }
    $total = (int) Db::value("SELECT COUNT(*) FROM tasks t WHERE {$where}", $params);
    $rows = Db::select(
        "SELECT t.id, t.task_code, t.title, t.author_name, t.status, t.aigc_rate, t.char_count, t.consent_snapshot, t.created_at, u.email
         FROM tasks t LEFT JOIN users u ON u.id = t.user_id WHERE {$where} ORDER BY t.id DESC LIMIT {$size} OFFSET {$offset}",
        $params
    );
    render('admin_tasks', [
        'user' => $u, 'rows' => $rows, 'total' => $total, 'page' => $page, 'size' => $size, 'status' => (string) $status,
        'title' => '检测任务管理', 'subtitle' => '共 ' . number_format($total) . ' 个任务', 'active' => 'tasks', 'isAdmin' => true,
    ]);
    exit;

// ---------------------------------------------------------------- 后台：任务详情
case 'admin_report':
    $u = require_admin();
    $id = Input::id($_GET['id'] ?? null);
    $t = $id === null ? null : Db::one('SELECT t.*, u.email FROM tasks t LEFT JOIN users u ON u.id = t.user_id WHERE t.id = :id', ['id' => $id]);
    if ($t === null) {
        http_response_code(404);
        exit('任务不存在');
    }
    $report = null;
    if (is_string($t['report_json']) && $t['report_json'] !== '') {
        $d = json_decode($t['report_json'], true, 32);
        if (is_array($d)) {
            $report = $d;
        }
    }
    render('admin_report', [
        'user' => $u, 't' => $t, 'report' => $report,
        'title' => '任务详情', 'subtitle' => $t['task_code'], 'active' => 'tasks', 'isAdmin' => true,
    ]);
    exit;

// ---------------------------------------------------------------- 后台：工单管理
case 'admin_tickets':
    $u = require_admin();
    [$page, $size, $offset] = pager();
    $status = Input::enum($_GET['status'] ?? '', ['open', 'answered', 'closed', ''], '');
    $where = '1 = 1';
    $params = [];
    if ($status !== null && $status !== '') {
        $where .= ' AND t.status = :st';
        $params['st'] = $status;
    }
    $total = (int) Db::value("SELECT COUNT(*) FROM tickets t WHERE {$where}", $params);
    $rows = Db::select(
        "SELECT t.id, t.subject, t.category, t.status, t.created_at, t.updated_at, u.email
         FROM tickets t LEFT JOIN users u ON u.id = t.user_id WHERE {$where} ORDER BY t.updated_at DESC LIMIT {$size} OFFSET {$offset}",
        $params
    );
    render('admin_tickets', [
        'user' => $u, 'rows' => $rows, 'total' => $total, 'page' => $page, 'size' => $size, 'status' => (string) $status,
        'title' => '工单管理', 'subtitle' => '共 ' . number_format($total) . ' 个工单', 'active' => 'tickets', 'isAdmin' => true,
    ]);
    exit;

// ---------------------------------------------------------------- 后台：工单处理
case 'admin_ticket':
    $u = require_admin();
    $id = Input::id($_GET['id'] ?? ($_POST['id'] ?? null));
    $ticket = $id === null ? null : Db::one(
        'SELECT t.*, u.email, u.nickname FROM tickets t LEFT JOIN users u ON u.id = t.user_id WHERE t.id = :id',
        ['id' => $id]
    );
    if ($ticket === null) {
        http_response_code(404);
        exit('工单不存在');
    }
    $error = '';
    if (is_post()) {
        require_post_csrf();
        $action = Input::enum($_POST['action'] ?? '', ['reply', 'close'], 'reply');
        $now = date('Y-m-d H:i:s');
        if ($action === 'close') {
            Db::run('UPDATE tickets SET status = :s, updated_at = :now WHERE id = :id', ['s' => 'closed', 'now' => $now, 'id' => $id]);
            admin_log((int) $u['id'], 'ticket.close', 'ticket#' . $id);
            flash('ok', '工单已关闭');
            redirect('admin_ticket', ['id' => $id]);
        }
        $body = Input::requiredStr($_POST['body'] ?? null, 2000);
        if ($ticket['status'] === 'closed') {
            $error = '工单已关闭，如需继续请让用户新建工单';
        } elseif ($body === null || mb_strlen($body) < 2) {
            $error = '回复内容至少 2 个字';
        } else {
            Db::tx(function () use ($id, $u, $body, $now): void {
                Db::run(
                    'INSERT INTO ticket_messages (ticket_id, sender_type, sender_id, body, created_at) VALUES (:t, :st, :sid, :b, :now)',
                    ['t' => $id, 'st' => 'admin', 'sid' => (int) $u['id'], 'b' => $body, 'now' => $now]
                );
                Db::run('UPDATE tickets SET status = :s, updated_at = :now WHERE id = :id', ['s' => 'answered', 'now' => $now, 'id' => $id]);
            });
            admin_log((int) $u['id'], 'ticket.reply', 'ticket#' . $id);
            flash('ok', '已回复用户');
            redirect('admin_ticket', ['id' => $id]);
        }
    }
    $messages = Db::select('SELECT sender_type, body, created_at FROM ticket_messages WHERE ticket_id = :t ORDER BY id ASC LIMIT 500', ['t' => $id]);
    render('admin_ticket', [
        'user' => $u, 'ticket' => $ticket, 'messages' => $messages, 'error' => $error,
        'title' => '工单处理', 'subtitle' => '#' . $ticket['id'] . ' · ' . ticket_category_name((string) $ticket['category']), 'active' => 'tickets', 'isAdmin' => true,
    ]);
    exit;

// ---------------------------------------------------------------- 后台：操作日志
case 'admin_logs':
    $u = require_admin();
    [$page, $size, $offset] = pager();
    $total = (int) Db::value('SELECT COUNT(*) FROM admin_logs');
    $rows = Db::select(
        "SELECT l.action, l.target, l.detail, l.ip, l.created_at, u.nickname
         FROM admin_logs l LEFT JOIN users u ON u.id = l.admin_id ORDER BY l.id DESC LIMIT {$size} OFFSET {$offset}"
    );
    render('admin_logs', [
        'user' => $u, 'rows' => $rows, 'total' => $total, 'page' => $page, 'size' => $size,
        'title' => '操作日志', 'subtitle' => '管理员操作审计（共 ' . number_format($total) . ' 条）', 'active' => 'logs', 'isAdmin' => true,
    ]);
    exit;

// ---------------------------------------------------------------- 默认入口
default:
    redirect(current_user() === null ? 'login' : 'create');
}