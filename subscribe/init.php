<?php
/**
 * Плагин «Подписка» — init.php
 *
 * Форма подписки на рассылку для сайта: собирает email и отправляет их
 * в список Listmonk (публичный API, двойное подтверждение).
 *
 * Хуки:
 *   db.migrate             — журнал подписок (plugin_subscribe_log)
 *   front.router.before    — POST /subscribe (приём формы)
 *   twig.init              — функция subscribe_form() для темы
 */

use Core\PluginManager;

$pm = PluginManager::getInstance();
$pluginDir = __DIR__;

// === Автозагрузка классов плагина ===

spl_autoload_register(function ($class) use ($pluginDir) {
    $prefix = 'Plugins\\Subscribe\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $pluginDir . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

// === Миграции ===

$pm->addAction('db.migrate', function ($db) use ($pluginDir) {
    $file = $pluginDir . '/migrations/001_init.sql';
    if (!is_file($file)) {
        return;
    }
    $sql = (string) file_get_contents($file);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        try {
            $db->exec($statement);
        } catch (\Throwable $e) {
            error_log('subscribe: миграция не применилась - ' . $e->getMessage());
        }
    }
}, 10, 'subscribe');

// Плагин мог быть включён на уже работающем сайте, без прогона db.migrate.
try {
    $db = $pm->getDatabase();
    if ($db) {
        $exists = $db->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'plugin_subscribe_log'"
        )->fetch();
        if (!$exists) {
            $pm->doAction('db.migrate', $db);
        }
        // Согласие на рассылку (152-ФЗ): поля могли отсутствовать в старой базе.
        $cols = $db->query("PRAGMA table_info(plugin_subscribe_log)")->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $names = array_column($cols, 'name');
        if (!in_array('consent_version', $names, true)) {
            $db->exec("ALTER TABLE plugin_subscribe_log ADD COLUMN consent_version TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('consent_at', $names, true)) {
            $db->exec("ALTER TABLE plugin_subscribe_log ADD COLUMN consent_at DATETIME DEFAULT NULL");
        }
    }
} catch (\Throwable $e) {
    error_log('subscribe: инициализация не удалась - ' . $e->getMessage());
}

// === Приём формы: POST /subscribe ===

$pm->addAction('front.router.before', function ($path, $frontController) {
    $path = trim((string) $path, '/');
    if ($path === '') {
        $path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    }
    if ($path !== 'subscribe') {
        return;
    }
    try {
        \Plugins\Subscribe\Subscriber::handle();
    } catch (\Throwable $e) {
        error_log('subscribe: ' . $e->getMessage());
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Внутренняя ошибка'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}, 20, 'subscribe');

// === Функция для темы: {{ subscribe_form() }} ===

$pm->addAction('twig.init', function ($frontController, $twig) use ($pluginDir) {
    try {
        $loader = $twig->getLoader();
        if ($loader instanceof \Twig\Loader\FilesystemLoader) {
            $loader->addPath($pluginDir . '/views', 'subscribe');
        }

        $twig->addFunction(new \Twig\TwigFunction('subscribe_form', function () use ($twig) {
            $sObj = new \Plugins\Subscribe\Settings();
            $settings = $sObj->all();
            $settings['require_consent'] = $sObj->bool('require_consent', false) ? '1' : '0';

            // Пока не заданы адрес API и список - блок не показываем:
            // форма, которая заведомо не работает, хуже её отсутствия.
            if (trim((string) ($settings['api_url'] ?? '')) === ''
                || trim((string) ($settings['list_uuid'] ?? '')) === '') {
                return '';
            }

            $vars = array_merge([
                'title' => 'Письма с гидом',
                'text' => '',
                'button' => 'Подписаться',
                'placeholder' => 'Ваш email',
                'success_text' => 'Готово! Проверьте почту и подтвердите подписку.',
                'consent_note' => 'Нажимая кнопку, вы соглашаетесь с',
                'privacy_label' => 'политикой конфиденциальности',
                'privacy_url' => '/privacy',
                'consent_url' => '/consent-marketing',
                'consent_label' => 'Согласия на получение рекламных и информационных сообщений',
                'consent_version' => '2026-12-14',
            ], $settings);

            try {
                return $twig->render('@subscribe/form.html.twig', $vars);
            } catch (\Throwable $e) {
                error_log('subscribe: шаблон формы - ' . $e->getMessage());
                return '';
            }
        }, ['is_safe' => ['html']]));
    } catch (\Throwable $e) {
        error_log('subscribe: twig.init - ' . $e->getMessage());
    }
}, 10, 'subscribe');
