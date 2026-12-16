<?php
/**
 * Настройки плагина newsline.
 *
 * Схема и значения по умолчанию - в plugin.json (манифест), реальные значения
 * сайта - в таблице plugin_settings (их правит админка). Манифест не содержит
 * ничего про конкретный сайт: это продукт, а не конфиг.
 */

namespace Plugins\Newsline;

class Settings
{
    private const PLUGIN = 'newsline';

    /** @var array<string,mixed> */
    private array $values = [];

    /** @var array<string,string>|null */
    private ?array $stored = null;

    public function __construct()
    {
        $manifest = [];
        try {
            $manifest = \Core\PluginManager::getInstance()->getPlugin(self::PLUGIN) ?? [];
        } catch (\Throwable $e) {
            $manifest = [];
        }

        foreach ($manifest['settings'] ?? [] as $setting) {
            if (!is_array($setting) || !isset($setting['key'])) {
                continue;
            }
            $this->values[(string) $setting['key']] = $setting['value'] ?? ($setting['default'] ?? '');
        }
    }

    /** @return mixed */
    public function get(string $key, $default = '')
    {
        $stored = $this->stored();
        if (isset($stored[$key]) && $stored[$key] !== '') {
            return $stored[$key];
        }
        $value = $this->values[$key] ?? null;
        return ($value === null || $value === '') ? $default : $value;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->get($key, null);
        if ($value === null || $value === '') {
            return $default;
        }
        return (int) $value;
    }

    /**
     * Адрес страницы новостей без слэшей: так он и лежит в настройке.
     * Всё, что не буквы-цифры-дефис, выкидываем: путь идёт в маршрут.
     */
    public function pagePath(): string
    {
        $path = trim((string) $this->get('page_path', 'novosti'));
        $path = trim($path, '/');
        $path = preg_replace('~[^a-z0-9\-_/]~i', '', $path) ?? '';
        $path = trim($path, '/');
        return $path === '' ? 'novosti' : $path;
    }

    public function pageUrl(): string
    {
        return '/' . $this->pagePath();
    }

    /**
     * Фиды: строки «Название | адрес» или просто адрес.
     * Название по умолчанию - домен ленты.
     *
     * @return array<int, array{title:string,url:string}>
     */
    public function feeds(): array
    {
        $raw = (string) $this->get('feeds', '');
        $out = [];
        $seen = [];

        foreach (preg_split('~\r\n|\r|\n~', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (strpos($line, '|') !== false) {
                [$title, $url] = array_map('trim', explode('|', $line, 2));
            } else {
                $title = '';
                $url = $line;
            }

            if (!preg_match('~^https?://~i', $url)) {
                continue;
            }

            $key = strtolower($url);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($title === '') {
                $host = parse_url($url, PHP_URL_HOST) ?: $url;
                $title = preg_replace('~^www\.~i', '', (string) $host) ?? (string) $host;
            }

            $out[] = ['title' => $title, 'url' => $url];
        }

        return $out;
    }

    /** @return string[] теги, из которых модель выбирает один */
    public function topics(): array
    {
        $raw = (string) $this->get('topics', '');
        $out = [];
        foreach (preg_split('~,|\r\n|\r|\n~', $raw) ?: [] as $tag) {
            $tag = mb_strtolower(trim($tag));
            if ($tag !== '' && !in_array($tag, $out, true)) {
                $out[] = $tag;
            }
        }
        return $out;
    }

    public function timezone(): string
    {
        $tz = trim((string) $this->get('timezone', 'Europe/Moscow'));
        return $tz !== '' ? $tz : 'Europe/Moscow';
    }

    public function filmUrl(string $slug): string
    {
        $slug = trim($slug);
        if ($slug === '') {
            return '';
        }
        $pattern = (string) $this->get('film_url_pattern', '/film/{slug}');
        if ($pattern === '') {
            return '';
        }
        return str_replace('{slug}', rawurlencode($slug), $pattern);
    }

    /** @return array<string,string> */
    private function stored(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }

        $this->stored = [];
        try {
            $db = \Core\PluginManager::getInstance()->getDatabase();
            if (!$db) {
                return $this->stored;
            }
            $rows = $db->query(
                'SELECT setting_key, setting_value FROM plugin_settings WHERE plugin = ?',
                [self::PLUGIN]
            )->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows ?: [] as $row) {
                $this->stored[(string) $row['setting_key']] = (string) $row['setting_value'];
            }
        } catch (\Throwable $e) {
            // plugin_settings ещё нет - работаем на значениях по умолчанию
        }

        return $this->stored;
    }
}
