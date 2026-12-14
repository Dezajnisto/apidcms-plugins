<?php
/**
 * Настройки плагина subscribe.
 *
 * Схема и значения по умолчанию - в plugin.json (манифест), реальные значения
 * сайта - в таблице plugin_settings (их правит админка). Манифест не содержит
 * адресов и UUID конкретных сайтов: это данные, а не код.
 */

namespace Plugins\Subscribe;

class Settings
{
    private const PLUGIN = 'subscribe';

    /** @var array<string,mixed> */
    private array $values = [];

    /** @var array<string,string>|null */
    private ?array $stored = null;

    public function __construct()
    {
        try {
            $pm = \Core\PluginManager::getInstance();
            $manifest = $pm->getPlugin(self::PLUGIN) ?? [];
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

    public function get(string $key, $default = '')
    {
        $stored = $this->stored();
        if (isset($stored[$key]) && $stored[$key] !== '') {
            return $stored[$key];
        }
        $value = $this->values[$key] ?? null;
        return ($value === null || $value === '') ? $default : $value;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, null);
        if ($value === null) {
            return $default;
        }
        return !in_array($value, ['', '0', 'false', false], true);
    }

    /** Все настройки разом - для шаблона формы. */
    public function all(): array
    {
        $out = [];
        foreach (array_keys($this->values) as $key) {
            $out[$key] = (string) $this->get($key);
        }
        return $out;
    }

    /** @return array<string,string> */
    private function stored(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }
        $this->stored = [];
        try {
            $pm = \Core\PluginManager::getInstance();
            $db = $pm->getDatabase();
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
            // таблицы ещё нет - работаем на значениях по умолчанию
        }
        return $this->stored;
    }
}
