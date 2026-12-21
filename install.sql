-- LISUN AI Writer v2.8.0 schema reference.
-- Runtime upgrades use dbDelta() and a verified versioned migration in
-- includes/class-db.php. Replace {prefix} before running this manually.

CREATE TABLE IF NOT EXISTS `{prefix}lisun_ai_writer_groups` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL,
    `description` TEXT,
    `keywords` TEXT,
    `sort_order` INT DEFAULT 0,
    `cron_enabled` TINYINT(1) DEFAULT 0,
    `cron_interval` VARCHAR(20) DEFAULT 'daily',
    `cron_max_posts` INT DEFAULT 0,
    `cron_last_run` DATETIME DEFAULT NULL,
    `cycle_no` INT UNSIGNED NOT NULL DEFAULT 1,
    `cycle_completed_at_utc` DATETIME DEFAULT NULL,
    `last_scheduled_at_utc` DATETIME DEFAULT NULL,
    `ai_provider` VARCHAR(20) DEFAULT '',
    `ai_model` VARCHAR(100) DEFAULT '',
    `ai_temperature` DECIMAL(3,2) DEFAULT NULL,
    `ai_top_p` DECIMAL(3,2) DEFAULT NULL,
    `ai_max_tokens` INT DEFAULT NULL,
    `youtube_playlist` VARCHAR(500) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `{prefix}lisun_ai_writer_group_products` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `group_id` INT UNSIGNED NOT NULL,
    `product_id` BIGINT(20) UNSIGNED NOT NULL,
    `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `group_product` (`group_id`,`product_id`),
    KEY `product_id` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `{prefix}lisun_ai_writer_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `level` VARCHAR(20) NOT NULL DEFAULT 'info',
    `message` TEXT NOT NULL,
    `context` LONGTEXT,
    `product_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `post_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `tokens` INT UNSIGNED DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `level` (`level`),
    KEY `product_id` (`product_id`),
    KEY `post_id` (`post_id`),
    KEY `created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `{prefix}lisun_ai_writer_jobs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `active_key` CHAR(64) DEFAULT NULL,
    `group_id` INT UNSIGNED DEFAULT NULL,
    `product_id` BIGINT(20) UNSIGNED NOT NULL,
    `language` VARCHAR(10) NOT NULL DEFAULT 'en',
    `cycle_no` INT UNSIGNED DEFAULT NULL,
    `trigger_type` VARCHAR(20) NOT NULL DEFAULT 'manual',
    `requested_by` BIGINT(20) UNSIGNED DEFAULT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'queued',
    `attempt` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 3,
    `available_at_utc` DATETIME NOT NULL,
    `lease_owner` CHAR(36) DEFAULT NULL,
    `lease_expires_at_utc` DATETIME DEFAULT NULL,
    `provider` VARCHAR(30) NOT NULL DEFAULT '',
    `model` VARCHAR(100) NOT NULL DEFAULT '',
    `config_snapshot` LONGTEXT,
    `post_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `last_error_code` VARCHAR(64) DEFAULT NULL,
    `last_error_message` TEXT,
    `created_at_utc` DATETIME NOT NULL,
    `updated_at_utc` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `active_key` (`active_key`),
    KEY `status_available` (`status`,`available_at_utc`),
    KEY `lease_expiry` (`lease_expires_at_utc`),
    KEY `product_language` (`product_id`,`language`),
    KEY `group_cycle` (`group_id`,`cycle_no`),
    KEY `post_id` (`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `{prefix}lisun_ai_writer_api_calls` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `job_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `post_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `product_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `operation` VARCHAR(20) NOT NULL DEFAULT 'article',
    `provider` VARCHAR(30) NOT NULL DEFAULT '',
    `model_requested` VARCHAR(100) NOT NULL DEFAULT '',
    `model_returned` VARCHAR(100) NOT NULL DEFAULT '',
    `attempt_count` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `http_code` SMALLINT DEFAULT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'failed',
    `finish_reason` VARCHAR(50) DEFAULT NULL,
    `prompt_tokens` INT UNSIGNED DEFAULT NULL,
    `completion_tokens` INT UNSIGNED DEFAULT NULL,
    `cached_tokens` INT UNSIGNED DEFAULT NULL,
    `total_tokens` INT UNSIGNED DEFAULT NULL,
    `latency_ms` INT UNSIGNED DEFAULT NULL,
    `error_code` VARCHAR(64) DEFAULT NULL,
    `error_message` TEXT,
    `estimated_cost_cny` DECIMAL(16,6) DEFAULT NULL,
    `cost_basis` VARCHAR(100) DEFAULT NULL,
    `created_at_utc` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `job_id` (`job_id`),
    KEY `post_id` (`post_id`),
    KEY `provider_model` (`provider`,`model_returned`),
    KEY `created_at_utc` (`created_at_utc`),
    KEY `operation_status` (`operation`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
