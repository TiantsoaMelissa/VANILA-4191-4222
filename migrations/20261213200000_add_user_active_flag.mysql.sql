-- Activation et désactivation des comptes du personnel.
-- Un compte désactivé reste en base (et dans le journal) mais ne peut plus
-- se connecter : voir VanilaController::login().
ALTER TABLE `users` ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE `users` ADD INDEX `idx_users_is_active` (`is_active`);
