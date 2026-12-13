-- Corbeille : suppression logique des clients et des catégories.
-- Les produits ont déjà leur colonne deleted_at (20261209100000).
ALTER TABLE customers ADD COLUMN deleted_at DATETIME DEFAULT NULL;

ALTER TABLE categories ADD COLUMN deleted_at DATETIME DEFAULT NULL;

CREATE INDEX IF NOT EXISTS idx_customers_deleted_at
ON customers(deleted_at);

CREATE INDEX IF NOT EXISTS idx_categories_deleted_at
ON categories(deleted_at);

CREATE INDEX IF NOT EXISTS idx_products_deleted_at
ON products(deleted_at);
