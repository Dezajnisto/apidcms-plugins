<?php
/**
 * Приём подписки: POST /subscribe → публичный API Listmonk.
 *
 * Публичный эндпоинт Listmonk (/api/public/subscription) не отдаёт CORS,
 * поэтому браузер не может ходить туда напрямую - форма шлёт запрос сюда,
 * а PHP уже обращается к Listmonk со своего IP. Заодно здесь валидация
 * адреса, honeypot и лимит попыток с одного IP.
 */

namespace Plugins\Subscribe;

class Subscriber
{
    private const RATE_MAX = 10;        // попыток с одного IP
    private const RATE_WINDOW = 3600;   // за час

    /** Точка входа из init.php. */
    public static function handle(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::json(['ok' => false, 'error' => 'только POST'], 405);
        }

        $input = self::input();

        // Honeypot: поле .sub-hp скрыто от людей. Заполнил бот - отвечаем
        // «успехом», чтобы он не перебирал варианты, а в список ничего не идёт.
        if (!empty($input['website'])) {
            self::json(['ok' => true, 'text' => 'Готово! Проверьте почту и подтвердите подписку.']);
        }

        $settings = new Settings();
        if ($settings->bool('require_consent', false) && empty($input['consent'])) {
            self::json(['ok' => false, 'error' => 'Нужно согласие на получение рекламных и информационных сообщений.'], 422);
        }

        $email = trim((string) ($input['email'] ?? ''));
        if ($email === '' || mb_strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            self::json(['ok' => false, 'error' => 'Кажется, в адресе опечатка. Проверьте email.'], 422);
        }

        $consentVersion = '';
        if (!empty($input['consent'])) {
            $consentVersion = preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($input['consent_version'] ?? ''));
            if ($consentVersion === '' || $consentVersion === null) {
                $consentVersion = 'unknown';
            }
        }
        $api = rtrim((string) $settings->get('api_url'), '/');
        $listUuid = trim((string) $settings->get('list_uuid'));
        if ($api === '' || $listUuid === '') {
            error_log('subscribe: не заданы api_url или list_uuid');
            self::json(['ok' => false, 'error' => 'Подписка пока не настроена.'], 503);
        }

        $ip = self::clientIp();
        $ipHash = hash('sha256', $ip . '|subscribe');
        $db = self::db();

        if ($db) {
            try {
                $row = $db->query(
                    'SELECT COUNT(*) AS n FROM plugin_subscribe_log WHERE ip_hash = ? AND created_at > datetime("now", ?)',
                    [$ipHash, '-' . self::RATE_WINDOW . ' seconds']
                )->fetch(\PDO::FETCH_ASSOC);
                if ((int) ($row['n'] ?? 0) >= self::RATE_MAX) {
                    self::json(['ok' => false, 'error' => 'Слишком много попыток, попробуйте позже.'], 429);
                }
            } catch (\Throwable $e) {
                // журнал недоступен - подписку из-за этого не ломаем
            }
        }

        // consent: true - Listmonk v7 требует явное согласие на рассылку
        // (сама строка согласия и ссылка на политику - в форме).
        $payload = json_encode([
            'email' => $email,
            'name' => self::nameFromEmail($email),
            'list_uuids' => [$listUuid],
            'consent' => true,
        ], JSON_UNESCAPED_UNICODE);

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content' => $payload,
                'timeout' => 8,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($api . '/api/public/subscription', false, $context);

        $code = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $code = (int) $m[1];
            }
        }

        if ($code >= 200 && $code < 300) {
            self::log($db, $email, $ipHash, 'ok', '', $consentVersion);
            self::json(['ok' => true, 'text' => (string) $settings->get('success_text')]);
        }

        $decoded = json_decode((string) $body, true);
        $message = is_array($decoded) ? (string) ($decoded['message'] ?? '') : '';
        $message = trim(strip_tags($message));
        if ($message === '' || mb_strlen($message) > 200) {
            $message = 'Не удалось подписаться. Попробуйте чуть позже.';
        }
        self::log($db, $email, $ipHash, 'error', $code . ' ' . $message, $consentVersion);
        error_log('subscribe: listmonk ответил ' . $code . ' ' . (string) $body);
        self::json(['ok' => false, 'error' => $message], 502);
    }

    private static function db()
    {
        try {
            return \Core\PluginManager::getInstance()->getDatabase();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function log($db, string $email, string $ipHash, string $status, string $error, string $consentVersion = 'unknown'): void
    {
        if (!$db) {
            return;
        }
        try {
            $db->query(
                'INSERT INTO plugin_subscribe_log (email, ip_hash, status, error, consent_version, consent_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$email, $ipHash, $status, mb_substr($error, 0, 300), $consentVersion, date('Y-m-d H:i:s')]
            );
        } catch (\Throwable $e) {
            // журнал - не критичная часть
        }
    }

    /** Имя для Listmonk: часть адреса до @ (пустое имя он не любит). */
    private static function nameFromEmail(string $email): string
    {
        $at = mb_strpos($email, '@');
        return $at === false ? 'Подписчик' : mb_substr($email, 0, $at);
    }

    /** @return array<string,mixed> */
    private static function input(): array
    {
        $raw = (string) file_get_contents('php://input');
        $json = json_decode($raw, true);
        if (is_array($json)) {
            return $json;
        }
        return is_array($_POST) ? $_POST : [];
    }

    private static function clientIp(): string
    {
        // За nginx: доверяем последнему адресу цепочки (его выставил наш прокси),
        // а не первому - первый может прислать сам клиент.
        $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            $parts = array_map('trim', explode(',', $xff));
            $candidate = end($parts);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    private static function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
