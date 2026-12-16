<?php
/**
 * Один прогон ленты: фиды -> свежие записи -> модель -> строки в базе.
 *
 * Запускается из двух мест: cron (bin/fetch.php) и кнопка «Обновить сейчас»
 * в админке. Поэтому здесь один вход run() и блокировка от наложения:
 * два одновременных прогона - это двойной счёт за токены и мусор в ленте.
 */

namespace Plugins\Newsline;

class Runner
{
    private $db;
    private Store $store;
    private Settings $settings;

    public function __construct($db, ?Settings $settings = null)
    {
        $this->db = $db;
        $this->settings = $settings ?? new Settings();
        $this->store = new Store($db, $this->settings);
    }

    /**
     * @param array{dry_run?:bool,limit?:int} $opts
     * @return array{ok:bool,error:string,candidates:int,published:int,skipped:int,note:string,items:array<int,array>}
     */
    public function run(array $opts = []): array
    {
        $result = [
            'ok' => false,
            'error' => '',
            'candidates' => 0,
            'published' => 0,
            'skipped' => 0,
            'note' => '',
            'items' => [],
        ];

        $dryRun = !empty($opts['dry_run']);

        try {
            date_default_timezone_set($this->settings->timezone());
        } catch (\Throwable $e) {
            // оставляем часовой пояс сервера
        }

        $lock = $dryRun ? null : $this->lock();
        if (!$dryRun && $lock === null) {
            $result['error'] = 'Прогон уже идёт: дождитесь его окончания';
            return $result;
        }

        $runId = $dryRun ? 0 : $this->store->startRun();

        try {
            // Чистка старого - до всего остального: если она упадёт, лента
            // просто останется на день длиннее, а не сорвёт прогон.
            $removed = $this->store->cleanup($this->settings->int('retention_days', 30));

            $candidates = $this->collect($opts);
            $result['candidates'] = count($candidates);

            if ($this->lastCollectError !== '') {
                $result['error'] = $this->lastCollectError;
                $this->store->finishRun($runId, $result);
                return $result;
            }

            if ($dryRun) {
                $result['ok'] = true;
                $result['items'] = $candidates;
                $result['note'] = 'пробный прогон: модель не вызывалась';
                return $result;
            }

            if (!$candidates) {
                $result['ok'] = true;
                $result['note'] = trim('новых записей нет' . ($removed > 0 ? ', удалено старых: ' . $removed : ''));
                $this->store->finishRun($runId, $result);
                $this->store->trimRuns(30);
                return $result;
            }

            $writer = new Writer($this->db, $this->settings);
            if (!$writer->ready()) {
                $result['error'] = 'Не задан ключ DeepSeek: встроенный ассистент - Настройки - AI';
                $this->store->finishRun($runId, $result);
                return $result;
            }

            $films = $this->films();
            $maxLines = max(1, $this->settings->int('max_lines', 12));

            // ids в ответе модели - номера внутри ЧАНКА, поэтому каждый
            // результат помнит свой чанк
            $written = [];
            foreach (array_chunk($candidates, 40) as $chunk) {
                $part = $writer->write($chunk, $films);
                foreach ($part as $row) {
                    $written[] = $row + ['_chunk' => $chunk];
                }
            }

            if ($writer->lastError() !== '' && !$written) {
                $result['error'] = $writer->lastError();
                $this->store->finishRun($runId, $result);
                return $result;
            }

            $usedIds = [];
            $blocked = [];

            foreach ($written as $row) {
                $chunk = $row['_chunk'];
                $ids = [];
                foreach ($row['ids'] as $n) {
                    if (isset($chunk[$n - 1])) {
                        $ids[] = $n - 1;
                    }
                }
                if (!$ids) {
                    continue;
                }

                // Одна запись не может стать основой двух строк
                $primaryIndex = null;
                foreach ($ids as $i) {
                    if (!isset($usedIds[$i])) {
                        $primaryIndex = $i;
                        break;
                    }
                }
                if ($primaryIndex === null) {
                    continue;
                }

                if ($result['published'] >= $maxLines) {
                    foreach ($ids as $i) {
                        $blocked[$i] = true;
                    }
                    continue;
                }

                $primary = $chunk[$primaryIndex];

                // Дата строки - самая свежая из записей события
                $published = (int) $primary['published'];
                foreach ($ids as $i) {
                    $published = max($published, (int) $chunk[$i]['published']);
                }

                $filmSlug = (string) $row['film'];
                $rowSave = [
                    'url' => $primary['url'],
                    'source_title' => $primary['source_title'],
                    'title_orig' => $primary['title'],
                    'line' => $row['line'],
                    'tag' => $row['tag'],
                    'film_slug' => $filmSlug,
                    'film_title' => $filmSlug !== '' ? ($films[$filmSlug] ?? '') : '',
                    'published_at' => date('Y-m-d H:i:s', $published > 0 ? $published : time()),
                    'status' => 'published',
                ];

                if (!$this->store->save($rowSave)) {
                    continue;
                }

                foreach ($ids as $i) {
                    $usedIds[$i] = true;
                }
                $result['published']++;
                $result['items'][] = $rowSave;

                // Остальные записи события - в skipped, чтобы не всплыли снова
                foreach ($ids as $i) {
                    if ($i === $primaryIndex) {
                        continue;
                    }
                    $this->store->save([
                        'url' => $chunk[$i]['url'],
                        'source_title' => $chunk[$i]['source_title'],
                        'title_orig' => $chunk[$i]['title'],
                        'status' => 'skipped',
                    ]);
                }
            }

            // Всё, что модель не взяла (или не влезло в лимит), помечаем
            // обработанным: иначе вчерашний мусор будет ходить в модель каждый день.
            foreach ($candidates as $i => $candidate) {
                if (isset($usedIds[$i]) || isset($blocked[$i])) {
                    continue;
                }
                $this->store->save([
                    'url' => $candidate['url'],
                    'source_title' => $candidate['source_title'],
                    'title_orig' => $candidate['title'],
                    'status' => 'skipped',
                ]);
            }

            $result['skipped'] = max(0, count($candidates) - $result['published']);

            $note = 'удалено старых: ' . $removed;
            if ($writer->lastError() !== '') {
                $note .= '; замечание модели: ' . $writer->lastError();
            }
            $result['note'] = $note;
            $result['ok'] = true;

            $this->store->finishRun($runId, $result);
            $this->store->trimRuns(30);
            $this->log($result);
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            $this->store->finishRun($runId, $result);
            error_log('newsline: прогон упал - ' . $e->getMessage());
        } finally {
            if ($lock !== null) {
                $this->unlock($lock);
            }
        }

        return $result;
    }

    /**
     * Собрать свежие записи из всех лент: не старше окна, не обработанные
     * раньше. Источники чередуются, чтобы длинная лента одного фида не
     * вытеснила остальные.
     *
     * @return array<int, array{url:string,title:string,summary:string,published:int,source_title:string}>
     */
    private function collect(array $opts): array
    {
        $feeds = $this->settings->feeds();
        if (!$feeds) {
            $this->lastCollectError = 'Не заданы RSS-фиды: плагин «Новости одной строкой» - Настройки';
            return [];
        }

        $windowHours = max(1, $this->settings->int('window_hours', 48));
        $perFeed = max(1, $this->settings->int('per_feed', 15));
        $maxCandidates = max(1, $this->settings->int('max_candidates', 40));
        if (!empty($opts['limit'])) {
            $maxCandidates = max(1, (int) $opts['limit']);
        }

        $since = time() - $windowHours * 3600;

        $buckets = [];
        $allUrls = [];

        foreach ($feeds as $feed) {
            $items = Feeds::fetch($feed['url'], $feed['title']);
            $bucket = [];
            foreach ($items as $item) {
                if (!empty($item['published']) && $item['published'] < $since) {
                    continue;
                }
                if (!preg_match('~^https?://~i', (string) $item['url'])) {
                    // ссылка обязана быть адресом страницы, а не ID в guid
                    continue;
                }
                $bucket[] = $item;
                if (count($bucket) >= $perFeed) {
                    break;
                }
            }
            if ($bucket) {
                $buckets[] = $bucket;
                foreach ($bucket as $item) {
                    $allUrls[] = $item['url'];
                }
            }
        }

        if (!$allUrls) {
            return [];
        }

        $known = $this->store->knownUrls($allUrls);

        // Чередуем источники: по одной записи из каждого, потом второй круг
        $out = [];
        $round = 0;
        while (count($out) < $maxCandidates) {
            $added = false;
            foreach ($buckets as $bucket) {
                $item = $bucket[$round] ?? null;
                if ($item === null) {
                    continue;
                }
                $added = true;
                if (isset($known[$item['url']])) {
                    continue;
                }
                $out[] = $item;
                if (count($out) >= $maxCandidates) {
                    break;
                }
            }
            if (!$added) {
                break;
            }
            $round++;
        }

        return $out;
    }

    /** @var string */
    public $lastCollectError = '';

    /**
     * Известные фильмы сайта: slug => «Название (год)».
     * Сайт отдаёт свой список через фильтр newsline.films - плагин не знает,
     * где у сайта каталог фильмов и есть ли он вообще.
     *
     * @return array<string,string>
     */
    private function films(): array
    {
        $out = [];
        try {
            $pm = \Core\PluginManager::getInstance();
            $films = $pm->applyFilters('newsline.films', []);
        } catch (\Throwable $e) {
            $films = [];
        }

        if (!is_array($films)) {
            return [];
        }

        foreach ($films as $film) {
            if (!is_array($film) || empty($film['slug']) || empty($film['title'])) {
                continue;
            }
            $slug = preg_replace('~[^a-z0-9\-_]~i', '', (string) $film['slug']) ?? '';
            if ($slug === '') {
                continue;
            }
            $label = (string) $film['title'];
            if (!empty($film['year'])) {
                $label .= ' (' . (int) $film['year'] . ')';
            }
            $out[$slug] = $label;
        }

        // Модели отдаём компактный список: больше сотни фильмов только
        // раздувают запрос, а точное совпадение всё равно редкость
        if (count($out) > 100) {
            $out = array_slice($out, 0, 100, true);
        }

        return $out;
    }

    /** @return resource|null */
    private function lock()
    {
        $dir = defined('STORAGE_PATH') ? STORAGE_PATH . '/cache' : sys_get_temp_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir . '/newsline.lock';

        $handle = @fopen($path, 'c');
        if (!$handle) {
            return null;
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        @ftruncate($handle, 0);
        @fwrite($handle, date('Y-m-d H:i:s') . ' pid ' . getmypid() . "\n");
        return $handle;
    }

    private function unlock($handle): void
    {
        @flock($handle, LOCK_UN);
        @fclose($handle);
    }

    /** Короткая строка в storage/logs/newsline.log: cron отрабатывает молча. */
    private function log(array $result): void
    {
        if (!defined('STORAGE_PATH')) {
            return;
        }
        $dir = STORAGE_PATH . '/logs';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $line = date('Y-m-d H:i:s') . ' прогон: кандидатов ' . $result['candidates']
            . ', опубликовано ' . $result['published']
            . ', пропущено ' . $result['skipped']
            . ($result['note'] !== '' ? ', ' . $result['note'] : '')
            . ($result['error'] !== '' ? ', ошибка: ' . $result['error'] : '')
            . "\n";
        @file_put_contents($dir . '/newsline.log', $line, FILE_APPEND | LOCK_EX);
    }
}
