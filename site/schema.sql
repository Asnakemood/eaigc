-- ============================================================
-- 文鉴检测 · 论文 AIGC 检测平台 数据库结构
-- MySQL 8.0.36+ / utf8mb4 / InnoDB
-- 导入：mysql -u wenjian -p wenjian < database/schema.sql
-- ============================================================

SET NAMES utf8mb4;

-- 用户表（邮箱+验证码，无密码字段）
CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(254) NOT NULL,
  nickname VARCHAR(40) NOT NULL DEFAULT '',
  bio VARCHAR(200) NOT NULL DEFAULT '',
  avatar VARCHAR(80) NOT NULL DEFAULT '',          -- 随机文件名，位于 storage/avatars
  role ENUM('user','admin') NOT NULL DEFAULT 'user',
  status TINYINT NOT NULL DEFAULT 1,               -- 1 正常 / 0 禁用 / 2 已注销
  profile_completed TINYINT NOT NULL DEFAULT 0,    -- 首次注册须补全头像昵称简介
  data_consent TINYINT NOT NULL DEFAULT 0,         -- 同意检测数据用于改进算法
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uk_email (email),
  KEY idx_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 邮箱验证码（只存 HMAC，不存明文）
CREATE TABLE IF NOT EXISTS email_codes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(254) NOT NULL,
  purpose ENUM('login','delete') NOT NULL DEFAULT 'login',
  code_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  attempts TINYINT NOT NULL DEFAULT 0,
  used TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY idx_email_purpose (email, purpose, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 检测任务
CREATE TABLE IF NOT EXISTS tasks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task_code CHAR(20) NOT NULL,                     -- 对外编码 WJ+日期+随机
  user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(120) NOT NULL,
  author_name VARCHAR(60) NOT NULL,
  source_type ENUM('upload','text') NOT NULL,
  original_filename VARCHAR(255) NOT NULL DEFAULT '',
  stored_file VARCHAR(80) NOT NULL DEFAULT '',     -- upload 模式的落盘文件名（storage/tasks）
  content MEDIUMTEXT NOT NULL,                     -- 提取后的纯文本（≤3万字符）
  char_count INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('pending','processing','done','failed') NOT NULL DEFAULT 'pending',
  aigc_rate DECIMAL(5,2) NULL,                     -- 0.00–100.00
  report_json MEDIUMTEXT NULL,                     -- 检测引擎返回的结构化报告
  report_pass VARCHAR(16) NOT NULL DEFAULT '',      -- 报告编辑密码（PDF owner 密码，打开免密）
  external_id VARCHAR(120) NOT NULL DEFAULT '',    -- 引擎侧任务号（异步模式）
  consent_snapshot TINYINT NOT NULL DEFAULT 0,     -- 创建时的数据授权快照
  fail_reason VARCHAR(200) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uk_code (task_code),
  KEY idx_user (user_id, created_at),
  KEY idx_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 工单
CREATE TABLE IF NOT EXISTS tickets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  subject VARCHAR(100) NOT NULL,
  category ENUM('account','task','report','other') NOT NULL DEFAULT 'other',
  status ENUM('open','answered','closed') NOT NULL DEFAULT 'open',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_user (user_id, created_at),
  KEY idx_status (status, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id BIGINT UNSIGNED NOT NULL,
  sender_type ENUM('user','admin') NOT NULL,
  sender_id BIGINT UNSIGNED NOT NULL,
  body VARCHAR(2000) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_ticket (ticket_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 限频（验证码发送 / 校验失败 / 工单刷量），由 Throttle 使用
CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scope VARCHAR(32) NOT NULL,
  identifier VARCHAR(128) NOT NULL,
  ip VARCHAR(45) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_scope_ident (scope, identifier, created_at),
  KEY idx_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 管理员操作审计
CREATE TABLE IF NOT EXISTS admin_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_id BIGINT UNSIGNED NOT NULL,
  action VARCHAR(60) NOT NULL,
  target VARCHAR(120) NOT NULL DEFAULT '',
  detail VARCHAR(500) NOT NULL DEFAULT '',
  ip VARCHAR(45) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_admin (admin_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;