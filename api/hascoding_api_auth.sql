-- PHP Automatic CRUD Web API v2 - MySQL / MariaDB Schema

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";

CREATE TABLE IF NOT EXISTS `hascoding_api_auth` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL DEFAULT 'default',
  `auth_token` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Legacy plaintext token (optional)',
  `token_hash` CHAR(64) NULL DEFAULT NULL COMMENT 'SHA-256 hash of raw API token',
  `permissions` VARCHAR(100) NOT NULL DEFAULT '*' COMMENT 'Comma-separated HTTP methods (GET,POST,PUT,PATCH,DELETE) or *',
  `allowed_tables` TEXT NOT NULL DEFAULT '*' COMMENT 'Comma-separated table names or *',
  `rate_limit` INT(11) NULL DEFAULT NULL COMMENT 'Optional per-token requests per window override',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_date` DATETIME NULL DEFAULT NULL COMMENT 'Expiration timestamp (NULL = never expires)',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_token_hash` (`token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `hascoding_api_logs` (
  `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
  `token_id` INT(11) NULL DEFAULT NULL,
  `method` VARCHAR(10) NOT NULL,
  `path` VARCHAR(255) NOT NULL,
  `status_code` INT(11) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `duration_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_logs_created` (`created_at`),
  KEY `idx_logs_token` (`token_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Demo token (send this raw token in Authorization / X-API-Key header: "demo-secret-token-change-me")
-- SHA-256("demo-secret-token-change-me") = 9cd88adb0f10b97bfeb1978ae18b5c7bdd146049644733e2109c6649c7817ddc
INSERT INTO `hascoding_api_auth` (`name`, `token_hash`, `permissions`, `allowed_tables`, `is_active`, `last_date`)
VALUES
  ('Demo Admin Token', SHA2('demo-secret-token-change-me', 256), '*', '*', 1, NULL);

COMMIT;
