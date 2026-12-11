-- Esquema de base de datos para Control de Participación Sindical
-- Compatible con MySQL 8.0+ y MariaDB 10.3+ (Hosting OVH)

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS `settings` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` TEXT NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
    ('election_title', 'Control de Participación Sindical'),
    ('allow_registration', '1');

CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(80) NOT NULL,
    `full_name` VARCHAR(120) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('admin', 'representante', 'usuario') NOT NULL DEFAULT 'usuario',
    `status` ENUM('pendiente', 'activo', 'bloqueado') NOT NULL DEFAULT 'pendiente',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `approved_by` INT UNSIGNED NULL,
    `approved_at` DATETIME NULL,
    `last_login_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_users_username` (`username`),
    KEY `idx_users_status` (`status`),
    CONSTRAINT `fk_users_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `afiliados` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `nombre` VARCHAR(120) NOT NULL,
    `apellidos` VARCHAR(160) NOT NULL,
    `dni` VARCHAR(32) NOT NULL DEFAULT '',
    `localidad` VARCHAR(120) NOT NULL DEFAULT '',
    `observaciones` TEXT NULL,
    `search_text` VARCHAR(512) NOT NULL DEFAULT '',
    `ha_votado` TINYINT(1) NOT NULL DEFAULT 0,
    `votado_at` DATETIME NULL,
    `votado_por` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_afiliados_ha_votado` (`ha_votado`),
    KEY `idx_afiliados_localidad` (`localidad`),
    KEY `idx_afiliados_dni` (`dni`),
    KEY `idx_afiliados_updated` (`updated_at`),
    KEY `idx_afiliados_orden` (`apellidos`(80), `nombre`(80)),
    KEY `idx_afiliados_search` (`search_text`(191)),
    CONSTRAINT `fk_afiliados_votado_por` FOREIGN KEY (`votado_por`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_log` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NULL,
    `user_name` VARCHAR(120) NOT NULL DEFAULT '',
    `action` VARCHAR(50) NOT NULL,
    `target_type` VARCHAR(40) NOT NULL DEFAULT '',
    `target_id` INT UNSIGNED NULL,
    `details` TEXT NULL,
    `ip_address` VARCHAR(45) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_created` (`created_at`),
    KEY `idx_audit_action` (`action`),
    CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ip_address` VARCHAR(45) NOT NULL,
    `username` VARCHAR(80) NOT NULL DEFAULT '',
    `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_login_ip_time` (`ip_address`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
