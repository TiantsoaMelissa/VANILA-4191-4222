-- Journal des actions sensibles (traçabilité).
-- Ne contient jamais de mot de passe ni de jeton : voir App\Utils\AuditLogger.
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `action` VARCHAR(60) NOT NULL,
    `actor_type` ENUM('USER', 'CUSTOMER', 'ANONYMOUS', 'SYSTEM') NOT NULL DEFAULT 'SYSTEM',
    `actor_id` INT UNSIGNED NULL,
    `actor_label` VARCHAR(150) NULL,
    `target_type` VARCHAR(50) NULL,
    `target_id` INT UNSIGNED NULL,
    `details` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_logs_action` (`action`),
    KEY `idx_audit_logs_created_at` (`created_at`),
    KEY `idx_audit_logs_actor` (`actor_type`, `actor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
