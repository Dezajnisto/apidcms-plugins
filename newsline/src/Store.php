<?php
/**
 * Хранилище строк новостей.
 *
 * Одна таблица plugin_newsline: строка - это событие, пересказанное моделью.
 * Всё, что модель забраковала, тоже остаётся (status = 'skipped') - чтобы
 * следующий прогон не гонял те же адреса через модель заново.
 */

namespace Plugins\Newsline;

class Store
{
    private $db;
    private Settings $settings;

    public function __construct($db, ?Settings $settings = null)
    {
        $this->db = $db;
        $this->settings = $settings ?? new Settings();
    }

    public function db()
    {
        return $this->db;
    }

    /** @return array<string,bool> какие из адресов уже обработаны */
    public function knownUrls(array $urls): array
    {
        $urls = array_values(array_unique(array_filter(array_map('strval', $urls))));
        if (!$urls) {
            return [];
        }

        $out = [];
        foreach (array_chunk($urls, 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            try {
                $rows = $this->db->query(
                    "SELECT url FROM plugin_newsline WHERE url IN ($placeholders)",
                    $chunk
                )->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                error_log('newsline: knownUrls - ' . $e->getMessage());
                return [];
            }
            foreach ($rows ?: [] as $row) {
                $out[(string) $row['url']] = true;
            }
        }

        return $out;
    }

    /**
     * Записать строку. Повторный адрес молча игнорируется (UNIQUE).
     *
     * @param array<string,mixed> $row
     */
    public function save(array $row): bool
    {
        $now = date('Y-m-d H:i:s');
        try {
            $this->db->query(
                'INSERT OR IGNORE INTO plugin_newsline
                    (url, source_title, title_orig, line, tag, film_slug, film_title, published_at, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    (string) ($row['url'] ?? ''),
                    (string) ($row['source_title'] ?? ''),
                    (string) ($row['title_orig'] ?? ''),
                    (string) ($row['line'] ?? ''),
                    (string) ($row['tag'] ?? ''),
                    (string) ($row['film_slug'] ?? ''),
                    (string) ($row['film_title'] ?? ''),
                    (string) ($row['published_at'] ?? ''),
                    (string) ($row['status'] ?? 'published'),
                    $now,
                ]
            );
            return true;
        } catch (\Throwable $e) {
            error_log('newsline: save - ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Удалить всё, что старше срока хранения. Архива нет - лента живёт месяц.
     *
     * @return int сколько строк удалено
     */
    public function cleanup(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }
        $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);
        try {
            $stmt = $this->db->query(
                'DELETE FROM plugin_newsline
                  WHERE (published_at != \'\' AND published_at < ?)
                     OR (published_at = \'\' AND created_at < ?)',
                [$cutoff, $cutoff]
            );
            return (int) $stmt->rowCount();
        } catch (\Throwable $e) {
            error_log('newsline: cleanup - ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Опубликованные строки с фильтрами.
     *
     * @param array{tag?:string,q?:string,page?:int,per_page?:int} $filters
     * @return array{items:array<int,array>,total:int,pages:int,page:int,per_page:int,tags:array<string,int>}
     */
    public function query(array $filters = []): array
    {
        $tag = mb_strtolower(trim((string) ($filters['tag'] ?? '')));
        $q = trim((string) ($filters['q'] ?? ''));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 30)));

        $where = ["status = 'published'"];
        $params = [];

        if ($tag !== '') {
            $where[] = 'tag = ?';
            $params[] = $tag;
        }

        // Поиск по кириллице: SQLite LIKE регистр не знает, поэтому фильтруем
        // в PHP - строк за месяц немного (десятки), это дешевле, чем возиться
        // с регистром в SQL.
        $rows = [];
        try {
            $sql = 'SELECT * FROM plugin_newsline WHERE ' . implode(' AND ', $where)
                . ' ORDER BY published_at DESC, id DESC';
            $rows = $this->db->query($sql, $params)->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('newsline: query - ' . $e->getMessage());
            return ['items' => [], 'total' => 0, 'pages' => 0, 'page' => 1, 'per_page' => $perPage, 'tags' => []];
        }

        $tags = [];
        foreach ($rows as $row) {
            $t = (string) $row['tag'];
            if ($t !== '') {
                $tags[$t] = ($tags[$t] ?? 0) + 1;
            }
        }
        arsort($tags);

        if ($q !== '') {
            $needle = mb_strtolower($q);
            $rows = array_values(array_filter($rows, function ($row) use ($needle) {
                $haystack = mb_strtolower(
                    (string) $row['line'] . ' ' . (string) $row['title_orig'] . ' '
                    . (string) $row['film_title'] . ' ' . (string) $row['source_title']
                );
                return mb_strpos($haystack, $needle) !== false;
            }));
        }

        $total = count($rows);
        $pages = $total > 0 ? (int) ceil($total / $perPage) : 0;
        if ($pages > 0 && $page > $pages) {
            $page = $pages;
        }
        $items = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return [
            'items' => $items,
            'total' => $total,
            'pages' => $pages,
            'page' => $page,
            'per_page' => $perPage,
            'tags' => $tags,
        ];
    }

    /** @return array<int,array> последние опубликованные строки (для блока на главной) */
    public function latest(int $limit = 5): array
    {
        $limit = max(1, min(50, $limit));
        try {
            $rows = $this->db->query(
                "SELECT * FROM plugin_newsline WHERE status = 'published'
                  ORDER BY published_at DESC, id DESC LIMIT " . $limit
            )->fetchAll(\PDO::FETCH_ASSOC);
            return $rows ?: [];
        } catch (\Throwable $e) {
            error_log('newsline: latest - ' . $e->getMessage());
            return [];
        }
    }

    public function countPublished(): int
    {
        try {
            $row = $this->db->query(
                "SELECT COUNT(*) AS c FROM plugin_newsline WHERE status = 'published'"
            )->fetch(\PDO::FETCH_ASSOC);
            return (int) ($row['c'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function delete(int $id): void
    {
        try {
            $this->db->query('DELETE FROM plugin_newsline WHERE id = ?', [$id]);
        } catch (\Throwable $e) {
            error_log('newsline: delete - ' . $e->getMessage());
        }
    }

    // ===== Журнал прогонов =====

    public function startRun(): int
    {
        try {
            $this->db->query(
                'INSERT INTO plugin_newsline_run (started_at) VALUES (?)',
                [date('Y-m-d H:i:s')]
            );
            return (int) $this->db->getConnection()->lastInsertId();
        } catch (\Throwable $e) {
            error_log('newsline: startRun - ' . $e->getMessage());
            return 0;
        }
    }

    public function finishRun(int $id, array $stats): void
    {
        if ($id <= 0) {
            return;
        }
        try {
            $this->db->query(
                'UPDATE plugin_newsline_run
                    SET finished_at = ?, candidates = ?, published = ?, skipped = ?, error = ?, note = ?
                  WHERE id = ?',
                [
                    date('Y-m-d H:i:s'),
                    (int) ($stats['candidates'] ?? 0),
                    (int) ($stats['published'] ?? 0),
                    (int) ($stats['skipped'] ?? 0),
                    (string) ($stats['error'] ?? ''),
                    (string) ($stats['note'] ?? ''),
                    $id,
                ]
            );
        } catch (\Throwable $e) {
            error_log('newsline: finishRun - ' . $e->getMessage());
        }
    }

    public function lastRun(): ?array
    {
        try {
            $row = $this->db->query(
                'SELECT * FROM plugin_newsline_run ORDER BY id DESC LIMIT 1'
            )->fetch(\PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array<int,array> */
    public function runs(int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        try {
            $rows = $this->db->query(
                'SELECT * FROM plugin_newsline_run ORDER BY id DESC LIMIT ' . $limit
            )->fetchAll(\PDO::FETCH_ASSOC);
            return $rows ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Держим журнал коротким: он нужен только для «что было в последний раз». */
    public function trimRuns(int $keep = 30): void
    {
        try {
            $this->db->query(
                'DELETE FROM plugin_newsline_run WHERE id NOT IN
                    (SELECT id FROM plugin_newsline_run ORDER BY id DESC LIMIT ' . max(1, $keep) . ')'
            );
        } catch (\Throwable $e) {
            // не критично
        }
    }

    // ===== Представление для шаблонов =====

    /**
     * Готовые к выводу поля строки: дата, время, адрес фильма и подпись дня.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function present(array $row, Settings $settings): array
    {
        $ts = strtotime((string) $row['published_at']);
        if ($ts === false || $ts === 0) {
            $ts = strtotime((string) $row['created_at']) ?: time();
        }

        $months = [
            1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
            'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря',
        ];

        $day = date('Y-m-d', $ts);
        $label = date('j', $ts) . ' ' . ($months[(int) date('n', $ts)] ?? '');
        $year = date('Y', $ts);
        if ($year !== date('Y')) {
            $label .= ' ' . $year;
        }

        $filmSlug = trim((string) ($row['film_slug'] ?? ''));

        return [
            'id' => (int) $row['id'],
            'url' => (string) $row['url'],
            'line' => (string) $row['line'],
            'tag' => (string) $row['tag'],
            'source_title' => (string) $row['source_title'],
            'film_slug' => $filmSlug,
            'film_title' => (string) ($row['film_title'] ?? ''),
            'film_url' => $filmSlug !== '' ? $settings->filmUrl($filmSlug) : '',
            'published_at' => (string) $row['published_at'],
            'day' => $day,
            'day_label' => $label,
            'time' => date('H:i', $ts),
            'url_host' => preg_replace('~^www\.~i', '', (string) (parse_url((string) $row['url'], PHP_URL_HOST) ?: '')),
        ];
    }
}
