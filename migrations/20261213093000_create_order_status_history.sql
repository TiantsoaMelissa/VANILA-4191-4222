-- Historique des changements de statut des commandes.
CREATE TABLE IF NOT EXISTS order_status_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id INTEGER NOT NULL,
    old_status TEXT,
    new_status TEXT NOT NULL,
    changed_by_type TEXT NOT NULL DEFAULT 'SYSTEM'
        CHECK (changed_by_type IN ('USER', 'CUSTOMER', 'ANONYMOUS', 'SYSTEM')),
    changed_by_id INTEGER,
    changed_by_label VARCHAR(150),
    comment TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id)
);

CREATE INDEX IF NOT EXISTS idx_order_status_history_order
ON order_status_history(order_id, created_at);
