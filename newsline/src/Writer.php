<?php
/**
 * Пересказ новостей моделью: пачка записей из фидов -> строки по 1-2 фразы.
 *
 * Ходит через \Core\AI - ключ и модель берутся из настроек ИИ-ассистента
 * сайта (system_settings.ai_api_key / ai_model), поэтому отдельный ключ
 * плагину не нужен.
 *
 * Модель не пересказывает всё подряд: она редактор. Не кино, светская
 * хроника, сомнительные факты - пропускает. Строка длиннее лимита или с
 * длинным тире не сохраняется: значит, ответ не по формату.
 */

namespace Plugins\Newsline;

class Writer
{
    private $db;
    private Settings $settings;

    /** @var string */
    private string $lastError = '';

    public function __construct($db, ?Settings $settings = null)
    {
        $this->db = $db;
        $this->settings = $settings ?? new Settings();
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    /** Есть ли ключ: без него кнопка и cron честно говорят, чего не хватает. */
    public function ready(): bool
    {
        return $this->apiKey() !== '';
    }

    private function apiKey(): string
    {
        $key = '';
        try {
            $s = new \Core\Settings($this->db);
            $key = trim((string) $s->get('ai_api_key', ''));
        } catch (\Throwable $e) {
            $key = '';
        }

        if ($key === '') {
            try {
                $config = load_config('admin');
                $key = trim((string) ($config['ai']['api_key'] ?? ''));
            } catch (\Throwable $e) {
                $key = '';
            }
        }

        return $key;
    }

    private function model(): string
    {
        $model = trim((string) $this->settings->get('ai_model', ''));
        if ($model === '') {
            try {
                $s = new \Core\Settings($this->db);
                $model = trim((string) $s->get('ai_model', 'deepseek-chat'));
            } catch (\Throwable $e) {
                $model = 'deepseek-chat';
            }
        }
        return $model !== '' ? $model : 'deepseek-chat';
    }

    /**
     * Обработать пачку новостей.
     *
     * @param array<int, array{url:string,title:string,summary:string,published:int,source_title:string}> $candidates
     * @param array<string,string> $films slug => «Название (год)»
     * @return array<int, array{ids:array<int,int>,line:string,tag:string,film:string}>
     */
    public function write(array $candidates, array $films = []): array
    {
        $this->lastError = '';

        if (!$candidates) {
            return [];
        }

        $key = $this->apiKey();
        if ($key === '') {
            $this->lastError = 'Не задан ключ DeepSeek: встроенный ассистент - Настройки - AI';
            return [];
        }

        $maxChars = max(60, $this->settings->int('line_max_chars', 160));
        $topics = $this->settings->topics();

        $system = (string) $this->settings->get('prompt', '');
        $system = str_replace(
            ['{max_chars}', '{topics}'],
            [(string) $maxChars, $topics ? implode(', ', $topics) : 'по смыслу'],
            $system
        );

        // Промт стёрли в настройках - без инструкции модель начнёт сочинять
        // эссе вместо строк, поэтому короткий запасной вариант лучше пустоты.
        if (trim($system) === '') {
            $system = 'Ты редактор короткой ленты киноновостей. Из списка новостей выбери значимые события о кино'
                . ' и перескажи каждое одним-двумя предложениями, не длиннее ' . $maxChars . ' знаков.'
                . ' Только факты из текста, без домыслов, эмодзи и длинного тире.'
                . ($topics ? ' Тег - одно слово из списка: ' . implode(', ', $topics) . '.' : '')
                . ' Дубли одного события из разных источников объедини.
'
                . 'Ответ - только JSON: {"items":[{"ids":[1],"line":"...","tag":"...","film":""}]}';
        }

        $lines = [];
        foreach ($candidates as $index => $item) {
            $date = $item['published'] > 0 ? date('Y-m-d H:i', (int) $item['published']) : '';
            $lines[] = '#' . ($index + 1) . ' | ' . $item['source_title']
                . ($date !== '' ? ' | ' . $date : '')
                . "\nЗаголовок: " . $item['title']
                . ($item['summary'] !== '' ? "\nОписание: " . $item['summary'] : '');
        }

        $user = '';
        if ($films) {
            $user .= "Известные фильмы сайта (slug - название):\n";
            foreach ($films as $slug => $label) {
                $user .= $slug . ' - ' . $label . "\n";
            }
            $user .= "\n";
        }
        $user .= "Новости:\n" . implode("\n\n", $lines);

        try {
            $ai = new \Core\AI($key, $this->model());
            $raw = $ai->chat(
                [['role' => 'user', 'content' => $user]],
                $system,
                0.2,
                $this->maxTokens(count($candidates))
            );
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            return [];
        }

        $decoded = self::decodeJson($raw);
        if ($decoded === null) {
            $this->lastError = 'Модель вернула не JSON';
            return [];
        }

        $items = $decoded['items'] ?? [];
        if (!is_array($items)) {
            return [];
        }

        $out = [];
        $topicsLower = array_map('mb_strtolower', $topics);

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $ids = [];
            foreach ((array) ($item['ids'] ?? []) as $id) {
                $n = (int) $id;
                if ($n >= 1 && $n <= count($candidates)) {
                    $ids[] = $n;
                }
            }
            $ids = array_values(array_unique($ids));
            if (!$ids) {
                continue;
            }

            $line = self::sanitizeLine((string) ($item['line'] ?? ''));
            if ($line === '') {
                continue;
            }

            // Длинная строка - это уже не «одной строкой»: пропускаем, а не
            // режем по живому, иначе получится обрубок фразы.
            if (mb_strlen($line) > (int) round($maxChars * 1.15)) {
                continue;
            }

            $tag = mb_strtolower(trim((string) ($item['tag'] ?? '')));
            if ($tag !== '' && $topicsLower && !in_array($tag, $topicsLower, true)) {
                $tag = '';
            }

            $film = trim((string) ($item['film'] ?? ''));
            if ($film !== '' && !array_key_exists($film, $films)) {
                $film = '';
            }

            $out[] = [
                'ids' => $ids,
                'line' => $line,
                'tag' => $tag,
                'film' => $film,
            ];
        }

        return $out;
    }

    /** Ответ модели: чистый JSON, иногда в ```-блоке или с текстом вокруг. */
    private static function decodeJson(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $raw = preg_replace('~^```[a-z]*\s*~i', '', $raw) ?? $raw;
        $raw = preg_replace('~\s*```$~', '', $raw) ?? $raw;

        $data = json_decode($raw, true);
        if (is_array($data)) {
            return $data;
        }

        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $data = json_decode(substr($raw, $start, $end - $start + 1), true);
            if (is_array($data)) {
                return $data;
            }
        }

        return null;
    }

    /**
     * Строка новости: один абзац, без эмодзи и длинного тире.
     * Длинное тире в текстах сайта запрещено - только дефис.
     */
    public static function sanitizeLine(string $line): string
    {
        $line = trim($line);
        $line = preg_replace('~\s+~u', ' ', $line) ?? $line;
        // Кавычки-ёлочки оставляем, а вот обёртку модели в кавычки снимаем
        if (mb_strlen($line) > 1 && mb_strpos($line, '"') === 0 && mb_substr($line, -1) === '"') {
            $line = trim(mb_substr($line, 1, -1));
        }
        // Длинное тире - только дефис (типографика сайтов). En dash (5–7)
        // и минус не трогаем: это другие знаки.
        $line = str_replace('—', '-', $line);
        // Эмодзи: в строке новости им не место
        $line = preg_replace('~[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{2190}-\x{21FF}]~u', '', $line) ?? $line;
        $line = preg_replace('~\s+~u', ' ', $line) ?? $line;
        return trim($line);
    }

    private function maxTokens(int $count): int
    {
        // ~120 токенов на строку плюс запас на JSON-обёртку
        return min(4000, max(500, $count * 130 + 200));
    }
}
