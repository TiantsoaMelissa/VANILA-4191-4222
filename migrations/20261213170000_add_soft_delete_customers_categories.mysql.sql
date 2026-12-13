-- Corbeille : suppression logique des clients et des catégories.
-- Les produits ont déjà leur colonne deleted_at (20261209100000).
ALTER TABLE `customers` ADD COLUMN `deleted_at` DATETIME NULL;

ALTER TABLE `categories` ADD COLUMN `deleted_at` DATETIME NULL;

ALTER TABLE `customers` ADD INDEX `idx_customers_deleted_at` (`deleted_at`);

ALTER TABLE `categories` ADD INDEX `idx_categories_deleted_at` (`deleted_at`);

ALTER TABLE `products` ADD INDEX `idx_products_deleted_at` (`deleted_at`);
