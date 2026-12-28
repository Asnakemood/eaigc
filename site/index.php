<?php

declare(strict_types=1);

/* ============================================================================
 * E-AIGC · 单文件首页
 * ----------------------------------------------------------------------------
 * 一个 index.php 进来就是完整站点：样式、交互、插画全部内嵌，不依赖其他目录。
 * UI 遵循通用界面规范（MD3 浅色 / 单主色 / 无渐变 / 圆角五档）。
 * 安全遵循网站安全开发规范：输出编码、CSP nonce、安全响应头、PDO 真预处理。
 *
 * 后台可配置项：下方 $TEAM / $SPONSORS 两个数组为内置数据。
 * 若配置了 MySQL（见文件末尾注释中的建表语句），会优先读库，失败自动降级。
 * ========================================================================== */

// ---- 站点配置 ----
$SITE = [
    'name'    => 'E-AIGC',
    'github'  => 'https://github.com/Asnakemood/eaigc',
    'gitee'   => 'https://gitee.com/asnakemood/eaigc',
    'company' => '崇阳恒东洋教育科技有限公司',
    'lab'     => '陕西极码云教育科技工作室人工智能实验室',
    'email'   => 'help@exmc.cn',
    'icp'     => '鄂ICP备2026018240号-1',
    'icp_url' => 'https://beian.miit.gov.cn/',
];

// ---- 数据源：DB_DSN 为空则使用内置数据 ----
$DB_DSN  = getenv('EAIGC_DB_DSN') ?: '';
$DB_USER = getenv('EAIGC_DB_USER') ?: '';
$DB_PASS = getenv('EAIGC_DB_PASS') ?: '';

// ---- 错误处理：生产不回显堆栈 ----
$DEBUG = getenv('EAIGC_DEBUG') === '1';
ini_set('display_errors', $DEBUG ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// ---- 安全响应头 ----
$nonce = base64_encode(random_bytes(16));
if (!headers_sent()) {
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
    header(
        "Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-{$nonce}'; "
        . "style-src 'self' 'unsafe-inline' https://miaoda.feishu.cn; "
        . "font-src 'self' https://miaoda.feishu.cn; img-src 'self' data:; "
        . "connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'"
    );
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    header('Content-Type: text/html; charset=UTF-8');
}

/**
 * 输出编码：所有动态内容必须经过它。
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * 可选数据库读取。未配置或失败时返回 null，由调用方降级。
 *
 * @return PDO|null
 */
function db(): ?PDO
{
    global $DB_DSN, $DB_USER, $DB_PASS;
    static $pdo = null;
    static $tried = false;
    if ($tried) {
        return $pdo;
    }
    $tried = true;
    if ($DB_DSN === '') {
        return null;
    }
    try {
        $pdo = new PDO($DB_DSN, $DB_USER, $DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,   // 真预处理，防注入
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
    } catch (Throwable $ex) {
        error_log('[eaigc] db: ' . $ex->getMessage());
        $pdo = null;
    }
    return $pdo;
}

/** 读一张表，只允许白名单 SQL；失败返回 null。 */
function read_table(string $sql): ?array
{
    $pdo = db();
    if ($pdo === null) {
        return null;
    }
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        return $rows === [] ? null : $rows;
    } catch (Throwable $ex) {
        error_log('[eaigc] query: ' . $ex->getMessage());
        return null;
    }
}

// ---- 内置数据：开发团队（后台可覆盖） ----
$TEAM = [
    [
        'name'   => '算法研究组',
        'role'   => '把判断做得更准',
        'tasks'  => '模型训练 · 判定线校准 · 对抗测试',
        'email'  => 'help@exmc.cn',
        'bio'    => '他们读了二十多万段文字，反复对比人写的和 AI 写的差别，只为了让那一个分数更接近真实。',
    ],
    [
        'name'   => '引擎工程组',
        'role'   => '让检测跑得又快又稳',
        'tasks'  => '推理服务 · 长文处理 · 接口维护',
        'email'  => 'help@exmc.cn',
        'bio'    => '负责把模型装进服务里，让一千字的文章几秒内出结果，也让服务器在高峰时不至于排队太久。',
    ],
    [
        'name'   => '数据与评测组',
        'role'   => '守住样本的干净',
        'tasks'  => '语料清洗 · 指标评测 · 误报复核',
        'email'  => 'help@exmc.cn',
        'bio'    => '每一条训练语料都要查来源、去重复、标清楚；每一版上线前，都要先看它会不会冤枉人写的文章。',
    ],
    [
        'name'   => '产品与前端组',
        'role'   => '把结论讲成人话',
        'tasks'  => '报告设计 · 逐句标注 · 合规审查',
        'email'  => 'help@exmc.cn',
        'bio'    => '他们关心的是：一个不懂算法的老师，打开报告能不能五秒钟看明白结论，并且知道下一步该做什么。',
    ],
];

// ---- 内置数据：赞助商（后台可覆盖） ----
$SPONSORS = [
    ['name' => '崇阳恒东洋教育科技有限公司', 'logo' => '', 'link' => ''],
    ['name' => '陕西极码云教育科技工作室', 'logo' => '', 'link' => ''],
    ['name' => '赞助合作虚位', 'logo' => '', 'link' => ''],
    ['name' => '赞助合作虚位', 'logo' => '', 'link' => ''],
];

// 有数据库时优先读库（表结构见文件末尾注释）。SQL 为常量，不含任何外部输入。
$teamRows = read_table(
    "SELECT name, role, email, tasks, bio
       FROM eaigc_team_members
      WHERE status = 'on'
      ORDER BY sort_order ASC, id ASC
      LIMIT 24"
);
if (is_array($teamRows)) {
    $TEAM = $teamRows;
}

$sponsorRows = read_table(
    "SELECT name, logo, link
       FROM eaigc_sponsors
      WHERE status = 'on'
      ORDER BY sort_order ASC, id ASC
      LIMIT 48"
);
if (is_array($sponsorRows)) {
    $SPONSORS = $sponsorRows;
}

// ---- 名词解释：报告里会出现、但普通人不熟悉的词 ----
$GLOSSARY = [
    ['term' => 'AIGC', 'en' => 'AI 生成内容', 'desc' => 'Artificial Intelligence Generated Content 的缩写，指由人工智能（比如大语言模型）写出来的文字、图片、音频。它不是"人工智能"本身，而是"AI 做出来的东西"。'],
    ['term' => '疑似度', 'en' => '0–100 分', 'desc' => '我们给出的那个分数。分数越高，说明这段文字越像 AI 写的。它是个概率，不是判决书——82 分的意思是"很像"，不是"一定是"。'],
    ['term' => '判定线', 'en' => '参考分界线', 'desc' => '每个字数档都有自己的参考线。文章越长，线索越多，参考线就越低。所以不同长度的文章，分数不能直接横着比。'],
    ['term' => '困惑度', 'en' => 'Perplexity', 'desc' => '可以理解为"模型读这段话时有多意外"。AI 写的文字往往太顺、太符合预期，模型读起来毫不意外，困惑度就低。人写的文字常有跳跃和意外，困惑度偏高。'],
    ['term' => '召回', 'en' => '能抓到多少', 'desc' => '一百篇确实是 AI 写的文章里，我们成功指出了多少篇。召回 95% 就是一百篇抓到九十五篇，剩下五篇漏掉。'],
    ['term' => '误报', 'en' => '可能冤枉多少', 'desc' => '一百篇真人写的文章里，被我们误标成 AI 的有多少篇。这个数字永远不可能为零，所以我们才坚持"最终要人来判断"。'],
    ['term' => '逐句标注', 'en' => '一句一句看', 'desc' => '不只给整篇文章一个总分，还把每一句单独算一遍，把可疑的句子标出来。这样你能看到"到底是哪几句像 AI"，而不是被一个总分噎住。'],
    ['term' => '证据链', 'en' => '为什么这么判', 'desc' => '每一个结论背后都要有能核对的东西：句式是不是太工整、用词是不是太套路、节奏是不是太均匀。报告会把这些线索摆出来，让你自己也能复核。'],
    ['term' => '对抗改写', 'en' => '故意改得不像', 'desc' => '有人会用同义词替换、调换句式，试图把 AI 痕迹洗掉。我们专门拿一千篇这样改过的文章测过，绝大多数仍然能被认出来。'],
    ['term' => 'Token', 'en' => '词元', 'desc' => '模型处理文字的最小单位。一个汉字大约算一到两个 token。引擎按每 200 个 token 一段来读文章，就像人分段阅读一样。'],
    ['term' => '校准', 'en' => '把分数对齐真实', 'desc' => '模型最初算出来的只是个相对高低，不一定是真实概率。校准就是把它掰正，让"82 分"真的接近"82% 像 AI"，而不是随意的数字。'],
    ['term' => '短文本', 'en' => '300 字以内', 'desc' => '太短的文字线索不够，判断天然不稳。这类结果我们只作提示，并且会明确建议人工再看一遍——不会替你下结论。'],
];

// ---- 四档参考线（通俗表达） ----
$BANDS = [
    ['range' => '300 字以内', 'line' => '88', 'catch' => '八成左右', 'wrong' => '约六分之一', 'tip' => '只作提示，请一定人工复核'],
    ['range' => '300–800 字', 'line' => '70', 'catch' => '九成五', 'wrong' => '约十四分之一', 'tip' => '一段完整的作文、短评'],
    ['range' => '800–3,000 字', 'line' => '46', 'catch' => '九成九', 'wrong' => '约二十四分之一', 'tip' => '论文、报告、长篇稿件'],
    ['range' => '3,000 字以上', 'line' => '46', 'catch' => '九成九', 'wrong' => '约二十四分之一', 'tip' => '长文线索最充分，最可靠'],
];

// 内嵌插画（base64，避免任何外部依赖）
$IMG_HERO       = 'data:image/webp;base64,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';

$teamFallback = false;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="description" content="E-AIGC 是一个中英双语的文字来源检测工具：给出可解释的疑似度、逐句标注与可核对证据，帮助教研、出版与内容团队做出有据可查的判断。">
<meta name="theme-color" content="#f0f4f9">
<title>E-AIGC · 让每一段文字都被认真读懂</title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 40 40'%3E%3Crect width='40' height='40' rx='12' fill='%23d3e3fd'/%3E%3Cpath d='M13.5 11 5.5 20l8 9' stroke='%230b57d0' stroke-width='3.4' stroke-linecap='round' fill='none'/%3E%3Cpath d='M26.5 11l8 9-8 9' stroke='%230b57d0' stroke-width='3.4' stroke-linecap='round' fill='none'/%3E%3Ccircle cx='20' cy='20' r='3' fill='%230b57d0'/%3E%3C/svg%3E">
<link rel="preconnect" href="https://miaoda.feishu.cn">
<link rel="stylesheet" href="https://miaoda.feishu.cn/fonts/css2?family=Google+Sans:wght@400;500;700&family=Roboto:wght@400;500&family=Noto+Sans+SC:wght@400;500;700&display=swap">
<style>
/* ==========================================================================
   设计令牌（MD3 浅色）
   ========================================================================== */
:root{
  --bg:#f0f4f9;
  --surface:#ffffff;
  --surface-2:#f8fafd;
  --surface-3:#eef2f8;

  --primary:#0b57d0;
  --primary-hover:#0842a0;
  --primary-container:#d3e3fd;
  --on-primary-container:#041e49;
  --secondary-container:#c2e7ff;

  --tertiary:#146c2e;
  --tertiary-container:#c4eed0;
  --on-tertiary-container:#072711;
  --error:#b3261e;
  --error-container:#fce8e6;
  --on-error-container:#410e0b;
  --warn:#8a5100;
  --warn-container:#ffe0a8;

  --on-surface:#1f1f1f;
  --on-surface-variant:#444746;
  --on-surface-muted:#747a80;
  --outline:#8b9199;
  --outline-variant:#dfe3e8;

  --purple:#6750a4;
  --purple-container:#eaddff;
  --slate:#41464c;
  --slate-container:#e3e6ea;

  --r-1:12px;
  --r-2:16px;
  --r-3:24px;
  --r-4:28px;
  --r-pill:999px;

  --e1:0 1px 2px rgba(32,45,66,.05), 0 1px 3px 1px rgba(32,45,66,.06);
  --e2:0 2px 6px rgba(32,45,66,.06), 0 8px 24px rgba(32,45,66,.07);
  --e3:0 12px 40px rgba(32,45,66,.16);

  --font:"Google Sans","Roboto","Noto Sans SC","PingFang SC","Microsoft YaHei",sans-serif;
}

*,*::before,*::after{box-sizing:border-box}
html{-webkit-text-size-adjust:100%;scroll-behavior:smooth;scroll-padding-top:88px}
body{
  margin:0;
  background:var(--bg);
  color:var(--on-surface);
  font-family:var(--font);
  font-size:15px;
  line-height:1.6;
  -webkit-font-smoothing:antialiased;
}
h1,h2,h3,h4,p,ul,ol{margin:0}
ul,ol{padding:0;list-style:none}
img{max-width:100%;display:block}
a{color:inherit;text-decoration:none}
button{font:inherit;color:inherit;cursor:pointer;background:none;border:0}
input{font:inherit;color:inherit}

.num{font-variant-numeric:tabular-nums;font-feature-settings:"tnum"}
.i{width:24px;height:24px;flex:0 0 auto;stroke:currentColor;stroke-width:1.7;fill:none;stroke-linecap:round;stroke-linejoin:round}
.i-16{width:16px;height:16px}
.i-18{width:18px;height:18px}
.i-20{width:20px;height:20px}

:focus-visible{outline:2px solid var(--primary);outline-offset:2px}

/* ==========================================================================
   布局
   ========================================================================== */
.wrap{max-width:1120px;margin:0 auto;padding:0 16px}
@media(min-width:1024px){.wrap{padding:0 20px}}

.section{margin-top:64px}
.section-head{max-width:720px;margin-bottom:24px}
.sec-tag{display:inline-flex;align-items:center;gap:6px;height:26px;padding:0 12px;border-radius:var(--r-pill);background:var(--primary-container);color:var(--on-primary-container);font-size:12px;font-weight:500;margin-bottom:14px}
.sec-title{font-size:clamp(22px,4.4vw,30px);font-weight:500;line-height:1.3;letter-spacing:-.01em}
.sec-desc{margin-top:10px;font-size:15px;color:var(--on-surface-variant);line-height:1.75}

/* ==========================================================================
   导航
   ========================================================================== */
.site-header{
  position:sticky;top:0;z-index:60;
  background:var(--bg);
  border-bottom:1px solid transparent;
  transition:border-color .25s ease,box-shadow .25s ease;
}
.site-header.scrolled{border-bottom-color:var(--outline-variant);box-shadow:0 1px 2px rgba(32,45,66,.04)}
.header-row{display:flex;align-items:center;gap:16px;height:64px}
@media(min-width:1024px){.header-row{height:72px}}

.brand{display:flex;align-items:center;gap:10px;color:var(--primary);flex:0 0 auto}
.brand svg{width:32px;height:32px}
.brand-name{font-size:19px;font-weight:500;color:var(--on-surface);letter-spacing:.01em}

.nav{display:none;align-items:center;gap:4px;margin-left:14px}
@media(min-width:860px){.nav{display:flex}}
.nav a{
  display:inline-flex;align-items:center;height:44px;padding:0 18px;
  border-radius:var(--r-pill);font-size:14.5px;font-weight:500;
  color:var(--on-surface-variant);transition:background .2s ease,color .2s ease;
}
.nav a:hover{background:var(--surface-3)}
.nav a.active{background:var(--primary-container);color:var(--on-primary-container)}

.header-right{display:flex;align-items:center;gap:6px;margin-left:auto}
.btn{
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  height:44px;padding:0 22px;border-radius:var(--r-pill);
  font-size:14.5px;font-weight:500;white-space:nowrap;
  transition:background .2s ease,box-shadow .2s ease,transform .18s ease;
}
.btn-primary{background:var(--primary);color:#fff}
.btn-primary:hover{background:var(--primary-hover)}
.btn-primary:active{transform:scale(.98)}
.btn-ghost{background:var(--primary-container);color:var(--on-primary-container)}
.btn-ghost:hover{background:var(--secondary-container)}
.btn-line{border:1px solid var(--outline);background:var(--surface);color:var(--on-surface)}
.btn-line:hover{background:var(--surface-3)}
.btn-sm{height:40px;padding:0 16px;font-size:13.5px}

.icon-btn{
  display:inline-flex;align-items:center;justify-content:center;
  width:44px;height:44px;border-radius:var(--r-pill);
  color:var(--on-surface-variant);transition:background .2s ease,color .2s ease;
}
.icon-btn:hover{background:var(--surface-3);color:var(--primary)}

.console-btn{display:none}
@media(min-width:600px){.console-btn{display:inline-flex}}
.menu-btn{display:inline-flex}
@media(min-width:860px){.menu-btn{display:none}}

.mobile-nav{
  display:flex;flex-direction:column;gap:4px;
  padding:8px 16px 16px;border-top:1px solid var(--outline-variant);
  background:var(--bg);
}
.mobile-nav[hidden]{display:none}
.mobile-nav a{
  display:flex;align-items:center;height:48px;padding:0 18px;
  border-radius:var(--r-pill);font-size:15px;font-weight:500;
  color:var(--on-surface-variant);
}
.mobile-nav a:hover{background:var(--surface-3)}
.mobile-nav a.active{background:var(--primary-container);color:var(--on-primary-container)}

/* ==========================================================================
   主视觉
   ========================================================================== */
.hero{padding-top:28px}
.hero-card{
  display:flex;flex-direction:column;gap:28px;
  background:var(--surface);border-radius:var(--r-4);
  box-shadow:var(--e1);padding:32px 24px;overflow:hidden;
}
@media(min-width:860px){
  .hero-card{flex-direction:row;align-items:center;padding:48px 44px;gap:40px}
}
.hero-copy{flex:1 1 54%;min-width:0}
.hero-badge{
  display:inline-flex;align-items:center;gap:8px;
  height:30px;padding:0 14px;border-radius:var(--r-pill);
  background:var(--primary-container);color:var(--on-primary-container);
  font-size:12.5px;font-weight:500;
}
.hero-badge .dot{width:6px;height:6px;border-radius:var(--r-pill);background:var(--primary);flex:0 0 auto}
.hero-title{
  margin-top:20px;
  font-size:clamp(27px,5.8vw,40px);
  font-weight:500;line-height:1.26;letter-spacing:-.015em;
}
.hero-title em{font-style:normal;color:var(--primary)}
.hero-lead{
  margin-top:18px;max-width:36em;
  font-size:16px;line-height:1.8;color:var(--on-surface-variant);
}
.hero-actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:28px}
.hero-note{margin-top:20px;font-size:12.5px;color:var(--on-surface-muted);line-height:1.7}
.hero-art{flex:0 0 auto;display:flex;justify-content:center;align-items:center}
.hero-art img{width:min(300px,74vw);height:auto}
@media(min-width:860px){.hero-art img{width:330px}}

/* ==========================================================================
   指标条
   ========================================================================== */
.stats{display:grid;grid-template-columns:repeat(2,1fr);gap:12px;margin-top:14px}
@media(min-width:600px){.stats{grid-template-columns:repeat(4,1fr)}}
.stat{
  background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);
  padding:20px;display:flex;flex-direction:column;gap:6px;
}
.stat-num{font-size:clamp(24px,3.6vw,30px);font-weight:500;line-height:1.15;color:var(--primary)}
.stat-unit{font-size:13px;color:var(--on-surface-muted);margin-left:2px}
.stat-label{font-size:12.5px;color:var(--on-surface-variant);line-height:1.5}

/* ==========================================================================
   卡片网格
   ========================================================================== */
.grid{display:grid;grid-template-columns:1fr;gap:14px}
@media(min-width:600px){.grid-2{grid-template-columns:repeat(2,1fr)}}
@media(min-width:860px){.grid-3{grid-template-columns:repeat(3,1fr)}}
@media(min-width:1024px){.grid-4{grid-template-columns:repeat(4,1fr)}}

.card{
  background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);
  padding:22px;display:flex;flex-direction:column;gap:12px;
}
.icon-box{
  width:46px;height:46px;border-radius:var(--r-2);
  display:flex;align-items:center;justify-content:center;
  background:var(--primary-container);color:var(--on-primary-container);
  flex:0 0 auto;
}
.icon-box.green{background:var(--tertiary-container);color:var(--on-tertiary-container)}
.icon-box.slate{background:var(--slate-container);color:var(--slate)}
.icon-box.purple{background:var(--purple-container);color:var(--purple)}
.icon-box.warn{background:var(--warn-container);color:var(--warn)}
.card h3{font-size:16.5px;font-weight:500;line-height:1.4}
.card p{font-size:14px;line-height:1.75;color:var(--on-surface-variant)}

/* ==========================================================================
   三步原理
   ========================================================================== */
.steps{display:grid;grid-template-columns:1fr;gap:14px;margin-bottom:14px}
@media(min-width:860px){.steps{grid-template-columns:repeat(3,1fr)}}
.step{
  position:relative;
  background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);
  padding:26px 22px 22px;display:flex;flex-direction:column;gap:10px;
}
.step-index{
  position:absolute;top:18px;right:20px;
  font-size:34px;font-weight:500;line-height:1;
  color:var(--primary-container);
}
.step h3{font-size:16.5px;font-weight:500;position:relative}
.step p{font-size:14px;line-height:1.75;color:var(--on-surface-variant)}
.step-tag{
  display:inline-flex;align-self:flex-start;align-items:center;
  height:24px;padding:0 10px;border-radius:var(--r-pill);
  background:var(--surface-3);color:var(--on-surface-muted);
  font-size:11.5px;font-weight:500;
}

/* ==========================================================================
   三路线索
   ========================================================================== */
.axes{display:grid;grid-template-columns:1fr;gap:14px}
@media(min-width:860px){.axes{grid-template-columns:repeat(3,1fr)}}
.axis{background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);padding:22px;display:flex;flex-direction:column;gap:12px}
.axis-top{display:flex;align-items:center;justify-content:space-between;gap:10px}
.axis-name{display:inline-flex;align-items:center;gap:8px;font-size:14.5px;font-weight:500}
.axis-weight{font-size:12px;color:var(--on-surface-muted)}
.axis p{font-size:13.5px;line-height:1.75;color:var(--on-surface-variant)}
.meter{height:8px;border-radius:var(--r-pill);background:var(--surface-3);overflow:hidden}
.meter span{display:block;height:100%;border-radius:var(--r-pill);background:var(--primary);width:0;transition:width 1.1s cubic-bezier(.22,.9,.3,1)}
.meter.green span{background:var(--tertiary)}
.meter.slate span{background:var(--outline)}
.meter-label{font-size:11.5px;color:var(--on-surface-muted);margin-top:-6px}

/* ==========================================================================
   表格
   ========================================================================== */
.table-shell{background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);padding:22px;margin-top:14px}
.table-shell h3{font-size:16.5px;font-weight:500;margin-bottom:6px}
.table-note{font-size:13px;color:var(--on-surface-variant);line-height:1.7;margin-bottom:16px}
.tbl{width:100%;table-layout:fixed;border-collapse:collapse;font-size:14px}
.tbl thead th{
  text-align:left;font-size:12.5px;font-weight:500;color:var(--on-surface-muted);
  padding:10px 12px;background:var(--surface-2);
  border-bottom:1px solid var(--outline-variant);
}
.tbl thead th:first-child{border-radius:var(--r-1) 0 0 var(--r-1)}
.tbl thead th:last-child{border-radius:0 var(--r-1) var(--r-1) 0}
.tbl td{padding:13px 12px;border-bottom:1px solid var(--outline-variant);vertical-align:top;line-height:1.65}
.tbl tr:last-child td{border-bottom:0}
.tbl .line-cell{color:var(--primary);font-weight:500}
.tbl .tip-cell{font-size:12.5px;color:var(--on-surface-muted)}
.tbl-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch}

/* ==========================================================================
   团队
   ========================================================================== */
.member{display:flex;flex-direction:column;gap:12px}
.member-top{display:flex;align-items:center;gap:14px}
.avatar{
  width:54px;height:54px;border-radius:var(--r-pill);flex:0 0 auto;
  display:flex;align-items:center;justify-content:center;
  background:var(--primary-container);color:var(--on-primary-container);
  font-size:20px;font-weight:500;
  box-shadow:0 0 0 4px var(--surface-2);
}
.member-id{min-width:0}
.member-id h3{font-size:15.5px;font-weight:500}
.member-role{font-size:12.5px;color:var(--on-surface-muted);margin-top:2px}
.member-tasks{
  font-size:12.5px;color:var(--primary);font-weight:500;line-height:1.65;
  padding:8px 12px;border-radius:var(--r-1);background:var(--surface-2);
}
.member-bio{font-size:13.5px;line-height:1.75;color:var(--on-surface-variant);flex:1}
.member-mail{
  display:inline-flex;align-items:center;gap:6px;
  height:36px;font-size:13px;color:var(--primary);
  align-self:flex-start;padding:0 4px;
}
.member-mail:hover{text-decoration:underline}

/* ==========================================================================
   赞助商：无缝横滑（位移由脚本逐帧累加，避免百分比误差造成的堆叠）
   ========================================================================== */
.marquee{
  position:relative;overflow:hidden;
  background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);
  padding:28px 0;cursor:pointer;
}
.marquee:focus-visible{outline:2px solid var(--primary);outline-offset:3px}
.marquee-track{display:flex;width:max-content;will-change:transform}
.marquee-group{display:flex;align-items:center;gap:28px;padding-left:28px;flex:0 0 auto}
.logo-box{
  display:flex;align-items:center;justify-content:center;gap:12px;
  min-width:264px;height:88px;padding:0 32px;flex:0 0 auto;
  background:var(--surface-2);border:1px solid var(--outline-variant);
  border-radius:var(--r-2);
  transition:border-color .22s ease,box-shadow .22s ease,transform .22s ease;
}
a.logo-box:hover{border-color:var(--primary);box-shadow:var(--e1);transform:translateY(-2px)}
.logo-box img{max-height:44px;width:auto}
.logo-box.is-empty{border-style:dashed;background:transparent}
.logo-mark{width:30px;height:30px;color:var(--primary);flex:0 0 auto}
.logo-text{font-size:14px;font-weight:500;color:var(--on-surface-variant);white-space:nowrap}
.logo-empty-text{font-size:13px;color:var(--on-surface-muted);white-space:nowrap}
.marquee-hint{margin-top:14px;font-size:12px;color:var(--on-surface-muted)}

/* ==========================================================================
   名词解释
   ========================================================================== */
.glossary{background:var(--surface);border-radius:var(--r-3);box-shadow:var(--e1);padding:22px}
.search-box{
  display:flex;align-items:center;gap:10px;
  height:52px;padding:0 16px;margin-bottom:18px;
  background:var(--surface-2);border:1px solid transparent;
  border-radius:var(--r-2);color:var(--on-surface-muted);
  transition:border-color .2s ease;
}
.search-box:focus-within{border-color:var(--primary);background:var(--surface)}
.search-box input{
  flex:1;min-width:0;border:0;background:none;outline:none;
  font-size:16px;color:var(--on-surface);
}
.search-box input::placeholder{color:var(--on-surface-muted)}
.search-clear{
  display:none;align-items:center;justify-content:center;
  width:32px;height:32px;border-radius:var(--r-pill);
  color:var(--on-surface-muted);
}
.search-clear.show{display:inline-flex}
.search-clear:hover{background:var(--surface-3)}

.g-list{display:grid;grid-template-columns:1fr;gap:0}
.gl-row{
  display:grid;grid-template-columns:1fr;gap:4px;
  padding:16px 4px;border-bottom:1px solid var(--outline-variant);
}
@media(min-width:760px){
  .gl-row{grid-template-columns:200px 1fr;gap:20px;padding:18px 4px}
}
.gl-row:last-child{border-bottom:0}
.gl-term{display:flex;align-items:baseline;gap:8px;flex-wrap:wrap}
.gl-term strong{font-size:15px;font-weight:500}
.gl-term span{font-size:11.5px;color:var(--on-surface-muted)}
.gl-desc{font-size:13.5px;line-height:1.8;color:var(--on-surface-variant)}
.gl-empty{display:none;padding:32px 8px;text-align:center;font-size:14px;color:var(--on-surface-muted)}
.gl-empty.show{display:block}

/* ==========================================================================
   人文关怀
   ========================================================================== */
.human{
  background:var(--surface);border-radius:var(--r-4);box-shadow:var(--e1);
  padding:36px 24px;display:flex;flex-direction:column;gap:24px;
}
@media(min-width:860px){.human{padding:48px 44px;flex-direction:row;gap:44px}}
.human-copy{flex:1 1 56%;min-width:0}
.human-quote{
  position:relative;padding-left:20px;border-left:3px solid var(--primary);
  font-size:clamp(17px,2.6vw,21px);line-height:1.65;font-weight:500;
  color:var(--on-surface);
}
.human-text{margin-top:20px;font-size:15px;line-height:1.85;color:var(--on-surface-variant)}
.human-list{display:flex;flex-direction:column;gap:14px;margin-top:26px}
.human-item{display:flex;gap:12px;align-items:flex-start}
.human-item .tick{
  flex:0 0 auto;width:26px;height:26px;border-radius:var(--r-pill);
  display:flex;align-items:center;justify-content:center;
  background:var(--tertiary-container);color:var(--on-tertiary-container);
  margin-top:2px;
}
.human-item p{font-size:14px;line-height:1.8;color:var(--on-surface-variant)}
.human-side{
  flex:0 0 auto;display:flex;flex-direction:column;gap:12px;
  background:var(--surface-2);border-radius:var(--r-3);padding:22px;
  min-width:0;
}
@media(min-width:860px){.human-side{width:300px}}
.human-side h4{font-size:14.5px;font-weight:500}
.human-side p{font-size:13px;line-height:1.8;color:var(--on-surface-variant)}
.human-side .side-link{
  display:inline-flex;align-items:center;gap:6px;height:40px;
  font-size:13.5px;color:var(--primary);font-weight:500;
}
.human-side .side-link:hover{text-decoration:underline}

/* ==========================================================================
   免责声明：一张面板讲完三句，末尾接法规清单
   ========================================================================== */
.notice-board{
  margin-top:22px;background:var(--surface);border-radius:var(--r-4);
  box-shadow:var(--e1);overflow:hidden;
}
.notice-row{
  display:grid;grid-template-columns:36px 1fr;gap:16px;align-items:start;
  padding:22px clamp(18px,3vw,28px);
  border-bottom:1px solid var(--outline-variant);
}
.n-title{display:flex;align-items:center;gap:10px;margin-bottom:5px}
.notice-row:last-of-type{border-bottom:0}
.n-idx{
  font-size:12.5px;font-weight:500;color:var(--primary);padding-top:2px;
  font-variant-numeric:tabular-nums;letter-spacing:.08em;
}
.n-body h3{margin:0 0 5px;font-size:15.5px;font-weight:500;line-height:1.5}
.n-body p{margin:0;font-size:13.5px;line-height:1.82;color:var(--on-surface-variant);max-width:88ch}
.n-body p strong{color:var(--on-surface);font-weight:500}
.n-body a{color:var(--primary);font-weight:500}
.n-body a:hover{text-decoration:underline}
.n-ico{
  width:28px;height:28px;border-radius:var(--r-pill);flex:0 0 auto;
  display:flex;align-items:center;justify-content:center;
  background:var(--surface-3);color:var(--on-surface-variant);
}
.n-ico.warn{background:var(--warn-container);color:var(--warn)}
.n-ico svg{width:15px;height:15px}

.law-block{
  padding:22px clamp(18px,3vw,28px) 24px;background:var(--surface-2);
  border-top:1px solid var(--outline-variant);
}
.law-head{display:flex;flex-wrap:wrap;align-items:center;gap:9px}
.law-head svg{
  width:17px;height:17px;stroke:var(--error);stroke-width:1.8;
  fill:none;stroke-linecap:round;stroke-linejoin:round;flex:0 0 auto;
}
.law-head h3{margin:0;font-size:14.5px;font-weight:500}
.law-flag{
  display:inline-flex;align-items:center;height:22px;padding:0 9px;
  border-radius:var(--r-pill);background:var(--error-container);
  color:var(--on-error-container);font-size:11px;font-weight:500;
}
.law-grid{display:grid;gap:14px 26px;margin-top:16px;grid-template-columns:1fr}
@media(min-width:820px){.law-grid{grid-template-columns:1fr 1fr}}
.law-item{padding-left:12px;border-left:2px solid var(--error-container)}
.law-item b{display:block;font-size:12.5px;font-weight:500;color:var(--on-surface);line-height:1.6}
.law-item span{display:block;margin-top:2px;font-size:12px;line-height:1.7;color:var(--on-surface-variant)}
.law-item a{color:var(--primary)}
.law-item a:hover{text-decoration:underline}
.law-foot{
  margin:18px 0 0;padding-top:14px;border-top:1px solid var(--outline-variant);
  display:flex;flex-wrap:wrap;gap:10px;align-items:center;
  font-size:12px;color:var(--on-surface-muted);
}
.law-foot a{color:var(--primary);font-weight:500}
.law-foot a:hover{text-decoration:underline}

@media(max-width:640px){
  .notice-row{grid-template-columns:24px 1fr;gap:10px}
}

/* ==========================================================================
   页脚
   ========================================================================== */
.site-footer{
  margin-top:72px;background:var(--surface);
  border-top:1px solid var(--outline-variant);
}
.footer-inner{padding:40px 0 28px}
.footer-top{
  display:grid;grid-template-columns:1fr;gap:24px;
}
@media(min-width:760px){.footer-top{grid-template-columns:1.3fr 1fr 1fr 1fr}}
.footer-brand{display:flex;align-items:center;gap:10px;color:var(--primary)}
.footer-brand svg{width:32px;height:32px}
.footer-brand .brand-name{color:var(--on-surface)}
.footer-slogan{margin-top:12px;font-size:13px;line-height:1.8;color:var(--on-surface-muted);max-width:28em}
.footer-col .f-label{font-size:12px;color:var(--on-surface-muted);margin-bottom:6px}
.footer-col .f-value{font-size:13.5px;line-height:1.7;color:var(--on-surface-variant)}
.footer-col a.f-value{color:var(--primary)}
.footer-col a.f-value:hover{text-decoration:underline}
.footer-bottom{
  margin-top:28px;padding-top:18px;
  border-top:1px solid var(--outline-variant);
  display:flex;flex-wrap:wrap;gap:8px 20px;
  font-size:12.5px;color:var(--on-surface-muted);
}
.footer-bottom a{color:var(--on-surface-muted)}
.footer-bottom a:hover{color:var(--primary);text-decoration:underline}

/* ==========================================================================
   回到顶部 / 提示条
   ========================================================================== */
.to-top{
  position:fixed;right:16px;bottom:24px;z-index:70;
  width:46px;height:46px;border-radius:var(--r-pill);
  display:flex;align-items:center;justify-content:center;
  background:var(--surface);color:var(--primary);
  box-shadow:var(--e2);
  opacity:0;transform:translateY(12px);pointer-events:none;
  transition:opacity .25s ease,transform .25s ease;
}
.to-top.show{opacity:1;transform:none;pointer-events:auto}
.to-top:hover{background:var(--primary-container)}

.toast{
  position:fixed;left:50%;bottom:96px;z-index:80;
  transform:translate(-50%,12px);
  max-width:calc(100vw - 40px);
  padding:12px 20px;border-radius:var(--r-pill);
  background:#2b3038;color:#fff;font-size:13.5px;line-height:1.5;
  box-shadow:var(--e3);
  opacity:0;pointer-events:none;
  transition:opacity .25s ease,transform .25s ease;
}
.toast.show{opacity:1;transform:translate(-50%,0)}
@media(min-width:860px){.toast{bottom:32px}}

/* ==========================================================================
   入场动效
   ========================================================================== */
.reveal{opacity:0;transform:translateY(18px);transition:opacity .6s ease,transform .6s ease}
.reveal.in{opacity:1;transform:none}
.stagger-1{transition-delay:.06s}
.stagger-2{transition-delay:.12s}
.stagger-3{transition-delay:.18s}

@media(prefers-reduced-motion:reduce){
  html{scroll-behavior:auto}
  .reveal{opacity:1;transform:none;transition:none}
  .meter span{transition:none}
  *{animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important}
}

/* ==========================================================================
   小屏兜底
   ========================================================================== */
@media(max-width:374px){
  .hero-actions .btn{width:100%}
  .stats{grid-template-columns:1fr}
}
</style>
</head>
<body id="top">

<!-- ======================== 导航栏 ======================== -->
<header class="site-header" id="header">
  <div class="wrap">
    <div class="header-row">
      <a class="brand" href="#top" aria-label="回到首页顶部">
        <svg viewBox="0 0 40 40" fill="none" aria-hidden="true">
          <path d="M13.5 11 5.5 20l8 9" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
          <path d="M26.5 11l8 9-8 9" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
          <circle cx="20" cy="20" r="3" fill="currentColor"/>
        </svg>
        <span class="brand-name">E-AIGC</span>
      </a>

      <nav class="nav" aria-label="主导航">
        <a href="index.php" class="active" aria-current="page">首页</a>
        <a href="research.php">研究成果</a>
        <a href="about.php">关于</a>
      </nav>

      <div class="header-right">
        <a class="btn btn-primary btn-sm" href="console.php">
          <svg class="i i-18" viewBox="0 0 24 24" aria-hidden="true">
            <rect x="3" y="4" width="18" height="14" rx="2"/>
            <path d="M8 21h8M12 18v3"/>
          </svg>
          控制台
        </a>
        <a class="icon-btn" href="<?= e($SITE['github']) ?>" target="_blank" rel="noopener noreferrer" aria-label="在 GitHub 打开开源仓库">
          <svg class="i" viewBox="0 0 24 24" aria-hidden="true">
            <path d="M12 2a10 10 0 0 0-3.16 19.49c.5.09.68-.22.68-.48v-1.7c-2.78.6-3.37-1.34-3.37-1.34-.45-1.16-1.1-1.47-1.1-1.47-.9-.61.07-.6.07-.6 1 .07 1.52 1.02 1.52 1.02.89 1.52 2.34 1.08 2.91.83.09-.65.35-1.09.63-1.34-2.22-.25-4.55-1.11-4.55-4.94 0-1.09.39-1.99 1.03-2.69-.1-.25-.45-1.27.1-2.65 0 0 .84-.27 2.75 1.02a9.56 9.56 0 0 1 5 0c1.91-1.29 2.75-1.02 2.75-1.02.55 1.38.2 2.4.1 2.65.64.7 1.03 1.6 1.03 2.69 0 3.84-2.34 4.68-4.57 4.93.36.31.68.92.68 1.85V21c0 .27.18.58.69.48A10 10 0 0 0 12 2Z" fill="currentColor"/>
          </svg>
        </a>
        <button class="icon-btn menu-btn" id="menu-btn" type="button"
                aria-label="打开导航菜单" aria-expanded="false" aria-controls="mobile-nav">
          <svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
        </button>
      </div>
    </div>
  </div>

  <nav class="mobile-nav" id="mobile-nav" aria-label="移动端导航" hidden>
    <a href="index.php" class="active" aria-current="page">首页</a>
    <a href="research.php">研究成果</a>
    <a href="about.php">关于</a>
    <a href="console.php">检测控制台</a>
    <a href="<?= e($SITE['github']) ?>" target="_blank" rel="noopener noreferrer">GitHub 开源仓库</a>
  </nav>
</header>

<main>

<!-- ======================== 主视觉 ======================== -->
<section class="hero">
  <div class="wrap">
    <div class="hero-card reveal">
      <div class="hero-copy">
        <span class="hero-badge"><span class="dot" aria-hidden="true"></span>中英双语 · 文字来源检测</span>
        <h1 class="hero-title">让每一段文字<br>都被<em>认真读懂</em></h1>
        <p class="hero-lead">
          我们不做"抓作弊"的判官。E-AIGC 只是安静地读一遍你的文字，告诉你它有多像 AI 写的，
          把可疑的句子一句句指出来，并且说清楚依据——剩下的判断，永远留给人。
        </p>
        <div class="hero-actions">
          <a class="btn btn-primary" href="console.php">
            试一试，看看怎么判
            <svg class="i i-18" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
          </a>
          <a class="btn btn-line" href="#research">先看它怎么工作</a>
        </div>
        <p class="hero-note">不需要注册即可了解原理；检测结果仅供辅助判断，最终结论请由人来作出。</p>
      </div>
      <div class="hero-art">
        <img src="<?= e($IMG_HERO) ?>" alt="一份文档被逐句扫描、可疑句被标注的示意插画" width="800" height="800">
      </div>
    </div>

    <div class="stats">
      <div class="stat reveal stagger-1">
        <p class="stat-num"><span class="count" data-count="2.09" data-decimals="2">0</span><span class="stat-unit">万条</span></p>
        <p class="stat-label">用来校准的文档样本</p>
      </div>
      <div class="stat reveal stagger-2">
        <p class="stat-num"><span class="count" data-count="94.6" data-decimals="1">0</span><span class="stat-unit">%</span></p>
        <p class="stat-label">分辨人写与 AI 写的准确度</p>
      </div>
      <div class="stat reveal stagger-3">
        <p class="stat-num"><span class="count" data-count="2" data-decimals="0">0</span><span class="stat-unit">万句</span></p>
        <p class="stat-label">逐句标注覆盖的句子量</p>
      </div>
      <div class="stat reveal">
        <p class="stat-num"><span class="count" data-count="4" data-decimals="0">0</span><span class="stat-unit">档</span></p>
        <p class="stat-label">按文章长度分别给参考线</p>
      </div>
    </div>
  </div>
</section>

<!-- ======================== 项目介绍 ======================== -->
<section class="section" id="intro">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="sec-tag">项目介绍</span>
      <h2 class="sec-title">它能帮你做什么</h2>
      <p class="sec-desc">
        说得简单一点：你把一段文字放进来，它读完，给你一份看得懂的报告。
        报告里有一个总分、每句话的标记，还有"为什么这么判"的依据。
      </p>
    </div>

    <div class="grid grid-3">
      <article class="card reveal">
        <div class="icon-box" aria-hidden="true">
          <svg class="i" viewBox="0 0 24 24"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/></svg>
        </div>
        <h3>一份看得懂的报告</h3>
        <p>不堆术语。结论用一句话说清，分数旁边就写着参考线，你不需要懂算法也能判断该不该继续看下去。</p>
      </article>

      <article class="card reveal stagger-1">
        <div class="icon-box green" aria-hidden="true">
          <svg class="i" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M3.5 12h17M12 3c2.5 2.6 2.5 15.4 0 18M12 3c-2.5 2.6-2.5 15.4 0 18"/></svg>
        </div>
        <h3>中文英文都能读</h3>
        <p>中文、英文、中英混排都能处理。混排时它会一段一段认语言，再交给对应的方式去读，而不是硬套一种规则。</p>
      </article>

      <article class="card reveal stagger-2">
        <div class="icon-box purple" aria-hidden="true">
          <svg class="i" viewBox="0 0 24 24"><path d="M4 6h16M4 10h16M4 14h9M4 18h6"/><circle cx="18" cy="16.5" r="3.2"/><path d="m20.4 19 1.8 1.8"/></svg>
        </div>
        <h3>一句一句标出来</h3>
        <p>不只给整篇一个分数。它会告诉你哪几句最可疑、可疑到什么程度，你可以直接回到原文对照着看。</p>
      </article>

      <article class="card reveal">
        <div class="icon-box slate" aria-hidden="true">
          <svg class="i" viewBox="0 0 24 24"><path d="M4 19V9M10 19V5M16 19v-7M22 19h-20"/></svg>
        </div>
        <h3>分数有参照系</h3>
        <p>同样 80 分，短句和长文的含义完全不同。所以它按字数分了四档，每档都有自己的参考线，避免拿不同长度的分数乱比。</p>
      </article>

      <article class="card reveal stagger-1">
        <div class="icon-box warn" aria-hidden="true">
          <svg class="i" viewBox="0 0 24 24"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/></svg>
        </div>
        <h3>能导出、能存档</h3>
        <p>报告可以导出成 PDF、Word、表格和结构化数据。存档、申诉、回传系统都方便，不用再手工抄一遍。</p>
      </article>

      <article class="card reveal stagger-2">
        <div class="icon-box" aria-hidden="true">
          <svg class="i" viewBox="0 0 24 24"><rect x="4" y="11" width="16" height="9" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4M12 15v2"/></svg>
        </div>
        <h3>可以放进自己的机房</h3>
        <p>如果学校或单位不方便把文字传到外部，整套检测可以部署在内网，文章不出门，结果照样拿得到。</p>
      </article>
    </div>
  </div>
</section>

<!-- ======================== 原理介绍 ======================== -->
<section class="section" id="research">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="sec-tag">研究成果 · 原理</span>
      <h2 class="sec-title">它是怎么读一篇文章的</h2>
      <p class="sec-desc">
        可以把它想成一次体检：先分段，再从三个角度各查一遍，最后把三份结果合起来给结论。
        任何一项指标特别异常，都会把分数抬上去——因为我们不想因为"其他项看起来正常"就放过明显的问题。
      </p>
    </div>

    <div class="steps">
      <article class="step reveal">
        <span class="step-index num" aria-hidden="true">01</span>
        <span class="step-tag">第一步</span>
        <h3>先分段读</h3>
        <p>把文章按两百来个词元切成小段，像人读长文时一段一段看。太长会一次读不完，太碎又看不出整体语气，这个长度是反复试出来的。</p>
      </article>

      <article class="step reveal stagger-1">
        <span class="step-index num" aria-hidden="true">02</span>
        <span class="step-tag">第二步</span>
        <h3>三个角度各查一遍</h3>
        <p>查写作套路（是不是太像范文）、查读起来顺不顺（AI 的文字往往顺得没有意外）、查句子节奏（长短是不是均匀得不自然）。</p>
      </article>

      <article class="step reveal stagger-2">
        <span class="step-index num" aria-hidden="true">03</span>
        <span class="step-tag">第三步</span>
        <h3>合起来给结论</h3>
        <p>三份结果按"谁强谁说话"的方式合并，再对照这个字数档的参考线，得出"像 AI / 说不好 / 像人"三选一的判断，并附上依据。</p>
      </article>
    </div>

    <div class="axes">
      <article class="axis reveal">
        <div class="axis-top">
          <span class="axis-name">
            <svg class="i i-20" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg>
            写作套路
          </span>
          <span class="axis-weight">最常用的一路</span>
        </div>
        <p>排比、总分总、过渡词扎堆、"首先其次最后"的工整结构。AI 写东西常常太像一篇标准范文，这一路专门找这种"太规矩"的痕迹。</p>
        <div class="meter"><span data-fill="88"></span></div>
        <p class="meter-label">在判断中的分量：偏高</p>
      </article>

      <article class="axis reveal stagger-1">
        <div class="axis-top">
          <span class="axis-name">
            <svg class="i i-20" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 17c3-8 6 8 9 0s6-8 9 0"/></svg>
            读起来顺不顺
          </span>
          <span class="axis-weight">最难伪装的一路</span>
        </div>
        <p>用一个语言模型去"读"你的文章，看它读得有多意外。AI 写的句子太符合预期，模型读起来毫不费力，这本身就是很强的信号。</p>
        <div class="meter green"><span data-fill="76"></span></div>
        <p class="meter-label">在判断中的分量：中等</p>
      </article>

      <article class="axis reveal stagger-2">
        <div class="axis-top">
          <span class="axis-name">
            <svg class="i i-20" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h4l2-5 3 10 2-5h5"/></svg>
            句子节奏
          </span>
          <span class="axis-weight">只作参考</span>
        </div>
        <p>看句子的长短、标点的疏密。人写东西常常忽长忽短，AI 有时均匀得不自然。这一路单独判断力不够，所以只用来解释，不参与抬分。</p>
        <div class="meter slate"><span data-fill="34"></span></div>
        <p class="meter-label">在判断中的分量：仅解释</p>
      </article>
    </div>

    <div class="table-shell reveal">
      <h3>四档参考线</h3>
      <p class="table-note">
        文章越长，能看的线索越多，参考线就越低。下面表格的意思是：一篇这么长的文章，分数到这条线以上，就值得你认真看一眼。
        请把分数和它所在的档一起读，不要跨档横着比。
      </p>
      <div class="tbl-scroll">
        <table class="tbl">
          <thead>
            <tr>
              <th style="width:20%">文章长度</th>
              <th style="width:14%">参考线</th>
              <th style="width:18%">大致能抓到</th>
              <th style="width:18%">可能冤枉</th>
              <th style="width:30%">适用场景</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($BANDS as $band): ?>
            <tr>
              <td><?= e($band['range']) ?></td>
              <td class="line-cell num"><?= e($band['line']) ?> 分</td>
              <td class="num"><?= e($band['catch']) ?></td>
              <td class="num"><?= e($band['wrong']) ?></td>
              <td class="tip-cell"><?= e($band['tip']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="table-note" style="margin-top:16px;margin-bottom:0">
        判定规则：分数高出参考线一大截，判为"像 AI"；在参考线附近，判为"说不好，需要人看"；明显低于参考线，判为"像人写"。
        三百字以内的短文，一律只作提示，并明确建议人工复核。
      </p>
    </div>
  </div>
</section>

<!-- ======================== 开发团队 ======================== -->
<section class="section" id="about">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="sec-tag">关于 · 开发团队</span>
      <h2 class="sec-title">一群把这件事当真的人</h2>
      <p class="sec-desc">
        来自<?= e($SITE['lab']) ?>。我们把它当成一件需要长期打磨的事，而不是一个上线就完的demo。
      </p>
    </div>

    <div class="grid grid-4">
      <?php foreach ($TEAM as $i => $m):
          $initial = mb_substr((string) $m['name'], 0, 1, 'UTF-8');
          $delay = 'stagger-' . (($i % 3) + 1);
      ?>
      <article class="card member reveal <?= e($delay) ?>">
        <div class="member-top">
          <span class="avatar" aria-hidden="true"><?= e($initial) ?></span>
          <div class="member-id">
            <h3><?= e($m['name']) ?></h3>
            <p class="member-role"><?= e($m['role']) ?></p>
          </div>
        </div>
        <p class="member-tasks"><?= e($m['tasks']) ?></p>
        <p class="member-bio"><?= e($m['bio']) ?></p>
        <a class="member-mail" href="mailto:<?= e($m['email']) ?>">
          <svg class="i i-16" viewBox="0 0 24 24" aria-hidden="true">
            <rect x="3" y="5" width="18" height="14" rx="2"/>
            <path d="m3 7 9 6 9-6"/>
          </svg>
          <?= e($m['email']) ?>
        </a>
      </article>
      <?php endforeach; ?>
    </div>

    <p class="marquee-hint">团队信息可以在后台维护；当前展示的是内置示例内容。</p>

    <!-- 赞助商 -->
    <div class="section-head reveal" style="margin-top:44px">
      <span class="sec-tag">赞助商</span>
      <h2 class="sec-title" style="font-size:clamp(20px,3.6vw,26px)">谢谢愿意支持这件事的伙伴</h2>
      <p class="sec-desc">开源研究不容易，感谢下面这些单位让它可以继续做下去。</p>
    </div>

    <div class="marquee reveal" id="marquee"
         role="button" tabindex="0"
         aria-label="赞助商列表，自动横向滚动，点按或按空格暂停">
      <div class="marquee-track" id="marquee-track">
        <?php for ($copy = 0; $copy < 2; $copy++): ?>
          <div class="marquee-group"<?= $copy === 1 ? ' aria-hidden="true"' : '' ?>>
          <?php foreach ($SPONSORS as $s):
              $logo = (string) ($s['logo'] ?? '');
              $link = (string) ($s['link'] ?? '');
              $name = (string) $s['name'];
              $empty = str_contains($name, '虚位');
              $tag = $link !== '' ? 'a' : 'div';
          ?>
          <<?= $tag ?> class="logo-box<?= $empty ? ' is-empty' : '' ?>"
            <?= $copy === 1 ? 'tabindex="-1"' : '' ?>
            <?= $link !== '' ? 'href="' . e($link) . '" target="_blank" rel="noopener noreferrer"' : '' ?>>
            <?php if ($logo !== ''): ?>
              <img src="<?= e($logo) ?>" alt="<?= e($name) ?>" loading="lazy" width="120" height="44">
            <?php elseif ($empty): ?>
              <span class="logo-empty-text">虚位以待 · 欢迎合作</span>
            <?php else: ?>
              <svg class="logo-mark" viewBox="0 0 40 40" fill="none" aria-hidden="true">
                <path d="M13.5 11 5.5 20l8 9" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M26.5 11l8 9-8 9" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
                <circle cx="20" cy="20" r="3" fill="currentColor"/>
              </svg>
              <span class="logo-text"><?= e($name) ?></span>
            <?php endif; ?>
          </</<?= $tag ?>>
          <?php endforeach; ?>
          </div>
        <?php endfor; ?>
      </div>
    </div>
    <p class="marquee-hint">
      点一下可以暂停滚动。<a href="mailto:<?= e($SITE['email']) ?>" style="color:var(--primary)"><?= e($SITE['email']) ?></a> 可以联系合作。
    </p>
  </div>
</section>

<!-- ======================== 名词解释 ======================== -->
<section class="section" id="glossary">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="sec-tag">名词目录</span>
      <h2 class="sec-title">报告里那些词，是什么意思</h2>
      <p class="sec-desc">
        检测报告里会冒出一些平时不太用的词。这一页把它们逐个讲清楚，看完你就不用再猜了。
      </p>
    </div>

    <div class="glossary reveal">
      <div class="search-box">
        <svg class="i i-20" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
        <input type="search" id="gl-input" placeholder="输入想查的词，比如「疑似度」「困惑度」" aria-label="搜索名词解释" autocomplete="off">
        <button class="search-clear" id="gl-clear" type="button" aria-label="清空搜索">
          <svg class="i i-16" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6l-12 12"/></svg>
        </button>
      </div>

      <div class="g-list" id="gl-list">
        <?php foreach ($GLOSSARY as $g): ?>
        <div class="gl-row" data-key="<?= e(mb_strtolower($g['term'] . ' ' . $g['en'], 'UTF-8')) ?>">
          <div class="gl-term">
            <strong><?= e($g['term']) ?></strong>
            <span><?= e($g['en']) ?></span>
          </div>
          <p class="gl-desc"><?= e($g['desc']) ?></p>
        </div>
        <?php endforeach; ?>
      </div>

      <p class="gl-empty" id="gl-empty">没有找到这个词。换个说法试试，或者写信告诉我们，我们来补上。</p>
    </div>
  </div>
</section>

<!-- ======================== 人文关怀 ======================== -->
<section class="section">
  <div class="wrap">
    <div class="human reveal">
      <div class="human-copy">
        <p class="human-quote">技术可以给结论，但不该替人做判断。</p>
        <p class="human-text">
          我们见过被一个分数吓到的学生，也见过因为误判而被质疑的老师。
          所以我们在这件事上一直很克制：报告里永远写"疑似"，永远标明误差，永远建议人工复核。
          一个工具的价值，不在于它多权威，而在于它让人更容易看清事实，而不是更害怕。
        </p>
        <div class="human-list">
          <div class="human-item">
            <span class="tick" aria-hidden="true">
              <svg class="i i-16" viewBox="0 0 24 24"><path d="M5 12l5 5 9-10"/></svg>
            </span>
            <p><strong>先说清楚边界。</strong>它判断的是"文字像不像 AI 写的"，不是"这个人有没有作弊"。作者是谁，它不知道，也不猜。</p>
          </div>
          <div class="human-item">
            <span class="tick" aria-hidden="true">
              <svg class="i i-16" viewBox="0 0 24 24"><path d="M5 12l5 5 9-10"/></svg>
            </span>
            <p><strong>永远保留人的位置。</strong>每一份报告都写着误差范围。处分、退稿、评级这类决定，必须由人看过原文之后才能作出。</p>
          </div>
          <div class="human-item">
            <span class="tick" aria-hidden="true">
              <svg class="i i-16" viewBox="0 0 24 24"><path d="M5 12l5 5 9-10"/></svg>
            </span>
            <p><strong>给被误判的人一个出口。</strong>如果你认为结果不对，可以提交复核，我们会由另一个人重新看一遍，并且把结论写回来。</p>
          </div>
        </div>
      </div>

      <aside class="human-side">
        <h4>如果你是被检测的一方</h4>
        <p>分数高不代表你做错了什么。AI 辅助写作的边界，在不同学校、不同单位并不一样，先看规则，再谈分数。</p>
        <h4>如果你是做判断的一方</h4>
        <p>把它当成一双"多看一遍的眼睛"，而不是一把尺子。它指出可疑之处，你来确认是否真的有问题。</p>
        <a class="side-link" href="mailto:<?= e($SITE['email']) ?>">
          写信给我们
          <svg class="i i-16" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
      </aside>
    </div>
  </div>
</section>

<!-- ======================== 免责声明 ======================== -->
<section class="section" id="disclaimer">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="sec-tag">免责声明</span>
      <h2 class="sec-title">用之前，三句话</h2>
      <p class="sec-desc">不看也行，但这三句决定了你怎么读那份报告。</p>
    </div>

    <div class="notice-board reveal">
      <article class="notice-row">
        <span class="n-idx" aria-hidden="true">01</span>
        <div class="n-body">
          <div class="n-title">
            <span class="n-ico warn" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round">
                <path d="M12 9v4M12 17h.01"/>
                <path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/>
              </svg>
            </span>
            <h3>分数是估计，不是判决</h3>
          </div>
          <p>
            给的是 0 到 100 的疑似度，不是事实本身。文章长短、文体、改过几遍，都会让这个数字上下浮动，
            <strong>误判是可能发生的。</strong>处分、退稿、商业决定这类事，必须由人读过原文之后再作。
          </p>
        </div>
      </article>

      <article class="notice-row">
        <span class="n-idx" aria-hidden="true">02</span>
        <div class="n-body">
          <div class="n-title">
            <span class="n-ico" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                <path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/>
              </svg>
            </span>
            <h3>开源，也接受被质疑</h3>
          </div>
          <p>
            检测能力搭在 Apache-2.0、MIT、BSD-3 许可的开源组件上，版权与许可文本都保留着；我们自己的代码也以 MIT 公开。
            如果你发现我们判错了，直接把例子发到仓库里，<a href="<?= e($SITE['github']) ?>" target="_blank" rel="noopener noreferrer">GitHub 仓库</a>（或 <a href="<?= e($SITE['gitee']) ?>" target="_blank" rel="noopener noreferrer">Gitee 镜像</a>）和邮箱都收。
          </p>
        </div>
      </article>

      <article class="notice-row">
        <span class="n-idx" aria-hidden="true">03</span>
        <div class="n-body">
          <div class="n-title">
            <span class="n-ico" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                <path d="M4 20h4l10-10-4-4-10 10v4Z"/><path d="M13 5l4 4"/>
              </svg>
            </span>
            <h3>最后那一栏，永远空着给人填</h3>
          </div>
          <p>
            报告不会写"判定抄袭"，也不会写"建议处分"。它只把可疑的句子和依据摆出来，
            结论栏留空——因为只有读过原文、知道来龙去脉的人，才有资格写那一行字。
          </p>
        </div>
      </article>

      <div class="law-block">
        <div class="law-head">
          <svg viewBox="0 0 24 24" aria-hidden="true">
            <path d="M12 3l7 4v5c0 4.5-3 8-7 9-4-1-7-4.5-7-9V7l7-4Z"/>
            <path d="M12 8v4M12 15h.01"/>
          </svg>
          <h3>法律提示：用 AI 代写论文，要担责</h3>
          <span class="law-flag">学术不端</span>
        </div>

        <div class="law-grid">
          <div class="law-item">
            <b>《中华人民共和国学位法》第三十七条</b>
            <span>代写、剽窃、伪造等学术不端，经学位评定委员会决议，不授予或撤销学位。<a href="https://www.gov.cn/yaowen/liebiao/202404/content_6947841.htm" target="_blank" rel="noopener noreferrer">原文</a></span>
          </div>
          <div class="law-item">
            <b>《学位论文作假行为处理办法》教育部令第 34 号</b>
            <span>购买、出售学位论文或代写的，依法给予处分，情节严重的开除学籍。</span>
          </div>
          <div class="law-item">
            <b>《高等学校预防与处理学术不端行为办法》第 40 号</b>
            <span>明确了学术不端行为的认定、调查与处理程序。</span>
          </div>
          <div class="law-item">
            <b>《人工智能生成合成内容标识办法》2025-09-01 施行</b>
            <span>AI 生成的内容，应当依法添加显式或隐式标识。</span>
          </div>
        </div>

        <p class="law-foot">
          本工具仅用于内容来源核验与学术研究，请勿用于代写、洗稿或规避检测。
          <a href="mailto:<?= e($SITE['email']) ?>">认为判错了？写信给我们</a>
        </p>
      </div>
    </div>
  </div>
</section>

<!-- ======================== 页脚 ======================== -->
<footer class="site-footer">
  <div class="wrap">
    <div class="footer-inner">
      <div class="footer-top">
        <div class="footer-brand-block">
          <div class="footer-brand">
            <svg viewBox="0 0 40 40" fill="none" aria-hidden="true">
              <path d="M13.5 11 5.5 20l8 9" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
              <path d="M26.5 11l8 9-8 9" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
              <circle cx="20" cy="20" r="3" fill="currentColor"/>
            </svg>
            <span class="brand-name">E-AIGC</span>
          </div>
          <p class="footer-slogan">
            一个克制的文字来源检测工具。给出依据，保留疑问，把最终判断交还给人。
          </p>
        </div>

        <div class="footer-col">
          <p class="f-label">开发商</p>
          <p class="f-value"><?= e($SITE['company']) ?></p>
        </div>

        <div class="footer-col">
          <p class="f-label">研究团队</p>
          <p class="f-value"><?= e($SITE['lab']) ?></p>
        </div>

        <div class="footer-col">
          <p class="f-label">联系我们</p>
          <p><a class="f-value" href="mailto:<?= e($SITE['email']) ?>"><?= e($SITE['email']) ?></a></p>
          <p><a class="f-value" href="<?= e($SITE['github']) ?>" target="_blank" rel="noopener noreferrer">GitHub 开源仓库</a></p>
          <p><a class="f-value" href="<?= e($SITE['gitee']) ?>" target="_blank" rel="noopener noreferrer">Gitee 镜像仓库</a></p>
        </div>
      </div>

      <div class="footer-bottom">
        <span>© <?= date('Y') ?> <?= e($SITE['company']) ?></span>
        <a href="<?= e($SITE['icp_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($SITE['icp']) ?></a>
        <span>本站内容仅供辅助判断，不构成任何正式结论</span>
      </div>
    </div>
  </div>
</footer>

<button class="to-top" id="to-top" type="button" aria-label="回到页面顶部">
  <svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V5m0 0-6 6m6-6 6 6"/></svg>
</button>

<div class="toast" id="toast" role="status" aria-live="polite"></div>

<script nonce="<?= e($nonce) ?>">
(function () {
  'use strict';

  var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---------------- 顶部导航：滚动后加分割线 ---------------- */
  var header = document.getElementById('header');
  var toTop = document.getElementById('to-top');

  function onScroll() {
    var y = window.scrollY || window.pageYOffset;
    if (header) header.classList.toggle('scrolled', y > 8);
    if (toTop) toTop.classList.toggle('show', y > 600);
  }
  window.addEventListener('scroll', onScroll, { passive: true });

  /* ---------------- 移动端菜单 ---------------- */
  var menuBtn = document.getElementById('menu-btn');
  var mobileNav = document.getElementById('mobile-nav');

  function closeMenu() {
    if (!mobileNav) return;
    mobileNav.hidden = true;
    menuBtn.setAttribute('aria-expanded', 'false');
    menuBtn.setAttribute('aria-label', '打开导航菜单');
  }

  if (menuBtn && mobileNav) {
    menuBtn.addEventListener('click', function () {
      var willOpen = mobileNav.hidden;
      mobileNav.hidden = !willOpen;
      menuBtn.setAttribute('aria-expanded', String(willOpen));
      menuBtn.setAttribute('aria-label', willOpen ? '关闭导航菜单' : '打开导航菜单');
    });

    mobileNav.querySelectorAll('a').forEach(function (a) {
      a.addEventListener('click', closeMenu);
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') {
        closeMenu();
      }
    });

    window.addEventListener('resize', function () {
      if (window.innerWidth >= 860) closeMenu();
    });
  }

  /* ---------------- 入场动效 ---------------- */
  var revealEls = document.querySelectorAll('.reveal');

  if (reduce || !('IntersectionObserver' in window)) {
    revealEls.forEach(function (el) { el.classList.add('in'); });
  } else {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('in');
        io.unobserve(entry.target);
      });
    }, { threshold: 0.08, rootMargin: '0px 0px -30px 0px' });

    revealEls.forEach(function (el) { io.observe(el); });
  }

  /* ---------------- 数字滚动 ---------------- */
  function animateNumber(el) {
    var target = parseFloat(el.getAttribute('data-count')) || 0;
    var decimals = parseInt(el.getAttribute('data-decimals') || '0', 10);

    if (reduce) {
      el.textContent = target.toFixed(decimals);
      return;
    }

    var start = null;
    var duration = 1400;

    function frame(ts) {
      if (start === null) start = ts;
      var p = Math.min((ts - start) / duration, 1);
      // easeOutCubic
      var eased = 1 - Math.pow(1 - p, 3);
      el.textContent = (target * eased).toFixed(decimals);
      if (p < 1) window.requestAnimationFrame(frame);
    }
    window.requestAnimationFrame(frame);
  }

  var counters = document.querySelectorAll('.count');
  if (reduce || !('IntersectionObserver' in window)) {
    counters.forEach(animateNumber);
  } else {
    var countIO = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        animateNumber(entry.target);
        countIO.unobserve(entry.target);
      });
    }, { threshold: 0.4 });
    counters.forEach(function (el) { countIO.observe(el); });
  }

  /* ---------------- 三路线索的横条 ---------------- */
  var meters = document.querySelectorAll('.meter span');
  if (meters.length) {
    if (reduce || !('IntersectionObserver' in window)) {
      meters.forEach(function (bar) {
        bar.style.width = bar.getAttribute('data-fill') + '%';
      });
    } else {
      var meterIO = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting) return;
          var bar = entry.target;
          var v = bar.getAttribute('data-fill') || '0';
          bar.style.width = v + '%';
          meterIO.unobserve(bar);
        });
      }, { threshold: 0.3 });
      meters.forEach(function (bar) { meterIO.observe(bar); });
    }
  }

  /* ---------------- 名词解释搜索 ---------------- */
  var glInput = document.getElementById('gl-input');
  var glList = document.getElementById('gl-list');
  var glEmpty = document.getElementById('gl-empty');
  var glClear = document.getElementById('gl-clear');

  if (glInput && glList) {
    var glRows = Array.prototype.slice.call(glList.querySelectorAll('.gl-row'));

    function filterGlossary() {
      var q = glInput.value.trim().toLowerCase();
      var shown = 0;

      glRows.forEach(function (row) {
        var key = row.getAttribute('data-key') || '';
        var hit = q === '' || key.indexOf(q) !== -1;
        row.style.display = hit ? '' : 'none';
        if (hit) shown++;
      });

      if (glEmpty) glEmpty.classList.toggle('show', shown === 0);
      if (glClear) glClear.classList.toggle('show', q !== '');
    }

    glInput.addEventListener('input', filterGlossary);

    if (glClear) {
      glClear.addEventListener('click', function () {
        glInput.value = '';
        filterGlossary();
        glInput.focus();
      });
    }
  }

  /* ---------------- 赞助商横滑：逐帧累加位移，循环点精确对齐 ---------------- */
  var marquee = document.getElementById('marquee');
  var track = document.getElementById('marquee-track');
  var group = track ? track.querySelector('.marquee-group') : null;

  if (marquee && track && group) {
    var offset = 0;        // 当前位移（负值向左）
    var oneWidth = 0;      // 一组的宽度，含左侧留白
    var hovering = false;
    var locked = false;    // 点按后锁定为暂停
    var speed = 30;        // 每秒位移像素
    var lastT = 0;
    var spriteRaf = null;

    function measureGroup() {
      oneWidth = group.getBoundingClientRect().width;
    }

    function tick(t) {
      if (!lastT) lastT = t;
      var dt = Math.min((t - lastT) / 1000, 0.05);
      lastT = t;

      if (!hovering && !locked && oneWidth > 1) {
        offset -= speed * dt;
        if (offset <= -oneWidth) {
          offset += oneWidth;   // 归位，两组图形完全重合，看不出接缝
        }
        track.style.transform = 'translate3d(' + offset.toFixed(2) + 'px,0,0)';
      }
      spriteRaf = window.requestAnimationFrame(tick);
    }

    if (reduce) {
      track.style.transform = 'none';
      marquee.removeAttribute('role');
      marquee.removeAttribute('tabindex');
    } else {
      measureGroup();
      window.requestAnimationFrame(tick);
      window.addEventListener('resize', function () { measureGroup(); });
      if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(function () { measureGroup(); });
      }

      marquee.addEventListener('mouseenter', function () { hovering = true; });
      marquee.addEventListener('mouseleave', function () { hovering = false; });
      marquee.addEventListener('click', function () { locked = !locked; });
      marquee.addEventListener('keydown', function (ev) {
        if (ev.key === ' ' || ev.key === 'Enter') {
          ev.preventDefault();
          locked = !locked;
        }
      });
    }
  }

  /* ---------------- 回到顶部 ---------------- */
  if (toTop) {
    toTop.addEventListener('click', function () {
      if (reduce) {
        window.scrollTo(0, 0);
      } else {
        window.scrollTo({ top: 0, behavior: 'smooth' });
      }
    });
  }

  /* ---------------- 提示条（用于尚未开放的功能，避免点了没反应） ---------------- */
  var toastEl = document.getElementById('toast');
  var toastTimer = null;

  function toast(msg) {
    if (!toastEl) return;
    toastEl.textContent = msg;
    toastEl.classList.add('show');
    if (toastTimer) window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(function () {
      toastEl.classList.remove('show');
    }, 2400);
  }

  /* ---------------- 首屏加载后刷新一次导航 ---------------- */
  onScroll();
  window.addEventListener('load', onScroll, { once: true });
})();
</script>

<?php
/* ============================================================================
 * 后台接入说明（不影响本页运行）
 * ----------------------------------------------------------------------------
 * 建表（MySQL 8.0+，utf8mb4）：
 *
 *   CREATE TABLE eaigc_team_members (
 *     id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 *     name VARCHAR(64) NOT NULL,
 *     role VARCHAR(64) NOT NULL DEFAULT '',
 *     email VARCHAR(128) NOT NULL DEFAULT '',
 *     tasks VARCHAR(255) NOT NULL DEFAULT '',
 *     bio VARCHAR(512) NOT NULL DEFAULT '',
 *     sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 *     status ENUM('on','off') NOT NULL DEFAULT 'on'
 *   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
 *
 *   CREATE TABLE eaigc_sponsors (
 *     id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 *     name VARCHAR(128) NOT NULL,
 *     logo VARCHAR(255) NOT NULL DEFAULT '',
 *     link VARCHAR(255) NOT NULL DEFAULT '',
 *     sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 *     status ENUM('on','off') NOT NULL DEFAULT 'on'
 *   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
 *
 * 配置环境变量后即可读库（未配置则用上面的内置数组）：
 *   EAIGC_DB_DSN=mysql:host=127.0.0.1;dbname=eaigc;charset=utf8mb4
 *   EAIGC_DB_USER=eaigc_app
 *   EAIGC_DB_PASS=（强随机密码）
 *
 * 生产建议：PHP ≥ 8.2.35（已修复 PHP2Shell 相关漏洞）、display_errors 关闭、
 * 数据库账号最小权限（只读即可）、Nginx 配置 noindex 与静态缓存。
 * ========================================================================== */
?>
</body>
</html>