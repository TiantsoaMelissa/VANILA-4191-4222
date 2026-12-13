-- Journal des actions sensibles (traçabilité).
-- Ne contient jamais de mot de passe ni de jeton : voir App\Utils\AuditLogger.
CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    action VARCHAR(60) NOT NULL,
    actor_type TEXT NOT NULL DEFAULT 'SYSTEM'
        CHECK (actor_type IN ('USER', 'CUSTOMER', 'ANONYMOUS', 'SYSTEM')),
    actor_id INTEGER,
    actor_label VARCHAR(150),
    target_type VARCHAR(50),
    target_id INTEGER,
    details TEXT,
    ip_address VARCHAR(45),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_audit_logs_action
ON audit_logs(action);

CREATE INDEX IF NOT EXISTS idx_audit_logs_created_at
ON audit_logs(created_at);

CREATE INDEX IF NOT EXISTS idx_audit_logs_actor
ON audit_logs(actor_type, actor_id);
