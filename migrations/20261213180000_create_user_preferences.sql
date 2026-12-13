-- Préférences d'affichage du personnel, conservées entre deux connexions.
-- Une ligne par utilisateur et par préférence (voir App\Utils\UserPreferences).
CREATE TABLE IF NOT EXISTS user_preferences (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    preference_key VARCHAR(60) NOT NULL,
    preference_value VARCHAR(100) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_user_preferences_unique
ON user_preferences(user_id, preference_key);
