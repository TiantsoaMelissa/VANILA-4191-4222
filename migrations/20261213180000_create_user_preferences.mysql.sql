-- Préférences d'affichage du personnel, conservées entre deux connexions.
-- Une ligne par utilisateur et par préférence (voir App\Utils\UserPreferences).
CREATE TABLE IF NOT EXISTS `user_preferences` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `preference_key` VARCHAR(60) NOT NULL,
    `preference_value` VARCHAR(100) NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_user_preferences_unique` (`user_id`, `preference_key`),
    CONSTRAINT `fk_user_preferences_user` FOREIGN KEY (`user_id`)
        REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
