-- LISUN AI Writer — 建表 SQL
-- 在 phpMyAdmin 中直接执行，或在 MySQL CLI 中运行
--
-- ⚠️⚠️⚠️ 重要：执行前必须替换表前缀！⚠️⚠️⚠️
--
-- 你的 WordPress 表前缀不一定是 wp_。
-- 请在下方 SQL 中将所有 {prefix} 替换为你的实际表前缀（如 wpxy_）。
--
-- 查询表前缀的方法（在 MySQL 中执行）：
--   SELECT DISTINCT SUBSTRING(table_name, 1, LOCATE('options', table_name) - 1) AS prefix
--   FROM information_schema.tables WHERE table_name LIKE '%options';
--
-- 示例（前缀为 wpxy_时）：
--   查找：{prefix}lisun_ai_writer_groups
--   替换：wpxy_lisun_ai_writer_groups

-- 表 1: 产品分组
CREATE TABLE IF NOT EXISTS `{prefix}lisun_ai_writer_groups` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`        VARCHAR(100) NOT NULL,
    `slug`        VARCHAR(100) NOT NULL,
    `description` TEXT,
    `keywords`    TEXT,
    `sort_order`  INT DEFAULT 0,
    `cron_enabled`    TINYINT(1) DEFAULT 0,
    `cron_interval`   VARCHAR(20) DEFAULT 'daily',
    `cron_max_posts`  INT DEFAULT 0,
    `cron_last_run`   DATETIME DEFAULT NULL,
    `ai_provider`     VARCHAR(20) DEFAULT '',
    `ai_model`        VARCHAR(50) DEFAULT '',
    `ai_temperature`  DECIMAL(3,2) DEFAULT NULL,
    `ai_top_p`        DECIMAL(3,2) DEFAULT NULL,
    `ai_max_tokens`   INT DEFAULT NULL,
    `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 表 2: 分组-产品关联
CREATE TABLE IF NOT EXISTS `{prefix}lisun_ai_writer_group_products` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `group_id`    INT UNSIGNED NOT NULL,
    `product_id`  BIGINT(20) UNSIGNED NOT NULL,
    `added_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `group_product` (`group_id`, `product_id`),
    KEY `product_id` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 表 3: 生成日志
CREATE TABLE IF NOT EXISTS `{prefix}lisun_ai_writer_logs` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `level`       VARCHAR(20) NOT NULL DEFAULT 'info',
    `message`     TEXT NOT NULL,
    `context`     LONGTEXT,
    `product_id`  BIGINT(20) UNSIGNED DEFAULT NULL,
    `post_id`     BIGINT(20) UNSIGNED DEFAULT NULL,
    `tokens`      INT UNSIGNED DEFAULT NULL,
    `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `level` (`level`),
    KEY `product_id` (`product_id`),
    KEY `post_id` (`post_id`),
    KEY `created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
