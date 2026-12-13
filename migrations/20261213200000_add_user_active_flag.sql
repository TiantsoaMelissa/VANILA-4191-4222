-- Activation et désactivation des comptes du personnel.
-- Un compte désactivé reste en base (et dans le journal) mais ne peut plus
-- se connecter : voir VanilaController::login().
ALTER TABLE users ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1
    CHECK (is_active IN (0, 1));

CREATE INDEX IF NOT EXISTS idx_users_is_active
ON users(is_active);
