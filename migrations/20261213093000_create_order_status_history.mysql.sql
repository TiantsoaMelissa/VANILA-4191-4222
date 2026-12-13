-- Historique des changements de statut des commandes.
CREATE TABLE IF NOT EXISTS `order_status_history` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `order_id` INT UNSIGNED NOT NULL,
    `old_status` VARCHAR(40) NULL,
    `new_status` VARCHAR(40) NOT NULL,
    `changed_by_type` ENUM('USER', 'CUSTOMER', 'ANONYMOUS', 'SYSTEM') NOT NULL DEFAULT 'SYSTEM',
    `changed_by_id` INT UNSIGNED NULL,
    `changed_by_label` VARCHAR(150) NULL,
    `comment` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_order_status_history_order` (`order_id`, `created_at`),
    CONSTRAINT `fk_order_status_history_order`
        FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
