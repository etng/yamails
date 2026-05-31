CREATE DATABASE IF NOT EXISTS `email`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `email`;

CREATE TABLE IF NOT EXISTS `mailboxes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `address` VARCHAR(320) NOT NULL,
  `local_part` VARCHAR(191) NOT NULL,
  `domain` VARCHAR(253) NOT NULL,
  `display_name` VARCHAR(255) NULL,
  `staff_name` VARCHAR(255) NULL,
  `department` VARCHAR(255) NULL,
  `note` TEXT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `cf_rule_id` VARCHAR(128) NULL,
  `cf_rule_name` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_mailboxes_address` (`address`),
  KEY `idx_mailboxes_enabled` (`enabled`),
  KEY `idx_mailboxes_domain` (`domain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `inbounds` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `mail_direction` VARCHAR(16) NOT NULL DEFAULT 'inbound',
  `mail_box` VARCHAR(16) NOT NULL DEFAULT 'inbox',
  `mail_status` VARCHAR(32) NOT NULL DEFAULT 'received',
  `received_at` DATETIME(6) NOT NULL,
  `sent_at` DATETIME(6) NULL,
  `envelope_from` VARCHAR(320) NOT NULL,
  `envelope_to` VARCHAR(320) NOT NULL,
  `header_from` TEXT NULL,
  `header_to` TEXT NULL,
  `cc` TEXT NULL,
  `reply_to` TEXT NULL,
  `subject` TEXT NULL,
  `text_body` MEDIUMTEXT NULL,
  `html_body` MEDIUMTEXT NULL,
  `message_id` VARCHAR(998) NULL,
  `in_reply_to` VARCHAR(998) NULL,
  `references_header` MEDIUMTEXT NULL,
  `date_header` DATETIME(6) NULL,
  `raw_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `raw_sha256` CHAR(64) NOT NULL,
  `headers_json` JSON NULL,
  `worker_payload_json` JSON NULL,
  `has_attachments` TINYINT(1) NOT NULL DEFAULT 0,
  `attachments_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_inbounds_raw_sha256` (`raw_sha256`),
  KEY `idx_inbounds_box_created` (`mail_box`, `created_at`),
  KEY `idx_inbounds_direction_status` (`mail_direction`, `mail_status`),
  KEY `idx_inbounds_envelope_to_created` (`envelope_to`, `created_at`),
  KEY `idx_inbounds_message_id` (`message_id`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `inbound_attachments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `inbound_id` BIGINT UNSIGNED NOT NULL,
  `filename` VARCHAR(1024) NULL,
  `content_type` VARCHAR(255) NULL,
  `content_id` VARCHAR(998) NULL,
  `disposition` VARCHAR(64) NULL,
  `size_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sha256` CHAR(64) NOT NULL,
  `storage_path` VARCHAR(2048) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_attachments_inbound` (`inbound_id`),
  KEY `idx_attachments_sha256` (`sha256`),
  CONSTRAINT `fk_inbound_attachments_inbound`
    FOREIGN KEY (`inbound_id`) REFERENCES `inbounds` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
