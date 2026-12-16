-- Новости одной строкой: сами строки и журнал прогонов.
-- Архива нет: записи старше retention_days удаляются при каждом прогоне.
CREATE TABLE IF NOT EXISTS plugin_newsline (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    url TEXT NOT NULL UNIQUE,
    source_title TEXT NOT NULL DEFAULT '',
    title_orig TEXT NOT NULL DEFAULT '',
    line TEXT NOT NULL DEFAULT '',
    tag TEXT NOT NULL DEFAULT '',
    film_slug TEXT NOT NULL DEFAULT '',
    film_title TEXT NOT NULL DEFAULT '',
    published_at TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'published',
    created_at TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS plugin_newsline_published ON plugin_newsline (status, published_at DESC);
CREATE INDEX IF NOT EXISTS plugin_newsline_tag ON plugin_newsline (tag);

CREATE TABLE IF NOT EXISTS plugin_newsline_run (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    started_at TEXT NOT NULL DEFAULT '',
    finished_at TEXT NOT NULL DEFAULT '',
    candidates INTEGER NOT NULL DEFAULT 0,
    published INTEGER NOT NULL DEFAULT 0,
    skipped INTEGER NOT NULL DEFAULT 0,
    error TEXT NOT NULL DEFAULT '',
    note TEXT NOT NULL DEFAULT ''
);
