-- Журнал подписок: антиспам (лимит попыток с одного IP) и видимость того,
-- что форма работает, до появления подписчиков в Listmonk.
-- Сам список подписчиков живёт в Listmonk, здесь только история попыток.
CREATE TABLE IF NOT EXISTS plugin_subscribe_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    email TEXT NOT NULL DEFAULT '',
    ip_hash TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'ok',
    error TEXT NOT NULL DEFAULT '',
    consent_version TEXT NOT NULL DEFAULT '',
    consent_at DATETIME DEFAULT NULL
);

CREATE INDEX IF NOT EXISTS idx_subscribe_log_ip
    ON plugin_subscribe_log (ip_hash, created_at);
