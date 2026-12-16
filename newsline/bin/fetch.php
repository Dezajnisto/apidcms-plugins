<?php
/**
 * CLI: один прогон ленты новостей (фиды -> модель -> строки в базе).
 *
 * Запуск по расписанию (cron раз в день):
 *   php /путь/к/сайту/public_html/plugins/newsline/bin/fetch.php
 *
 * Флаги:
 *   --dry-run   только собрать свежие записи из фидов и показать их,
 *               модель не вызывается и в базу ничего не пишется
 *   --limit=N   взять на разбор не больше N записей
 *   --quiet     не печатать отчёт (для cron)
 *
 * Код возврата: 0 - прогон прошёл, 1 - ошибка (нет фидов, нет ключа, сбой модели).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$projectRoot = dirname(__DIR__, 3);      // public_html
$coreDir = $projectRoot . '/www/core';

if (!is_file($coreDir . '/bootstrap.php')) {
    fwrite(STDERR, "Не найден движок apidcms: {$coreDir}/bootstrap.php\n");
    exit(1);
}

if (!defined('PROJECT_ROOT')) {
    define('PROJECT_ROOT', $projectRoot);
}
define('CORE_PATH', $coreDir);
// Database отказывается работать без явного контекста (см. Core\Database)
define('FRONT_ACCESS', true);

require CORE_PATH . '/bootstrap.php';

$config = load_config('front');

try {
    $db = new \Core\Database($config['database']);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Не подключиться к базе: ' . $e->getMessage() . "\n");
    exit(1);
}

// bootstrap уже загрузил плагины без базы; второй вызов с базой накатывает
// настройки из plugin_settings и запускает миграции
$pm = \Core\PluginManager::getInstance();
$pm->loadPlugins($db);

$plugin = $pm->getPlugin('newsline');
if (!$plugin || empty($plugin['enabled'])) {
    fwrite(STDERR, "Плагин newsline не найден или выключен\n");
    exit(1);
}

$opts = ['dry_run' => false, 'limit' => 0, 'quiet' => false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $opts['dry_run'] = true;
    } elseif ($arg === '--quiet' || $arg === '-q') {
        $opts['quiet'] = true;
    } elseif (preg_match('~^--limit=(\d+)$~', $arg, $m)) {
        $opts['limit'] = (int) $m[1];
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php plugins/newsline/bin/fetch.php [--dry-run] [--limit=N] [--quiet]\n";
        exit(0);
    }
}

try {
    $runner = new \Plugins\Newsline\Runner($db);
    $result = $runner->run($opts);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Прогон упал: ' . $e->getMessage() . "\n");
    exit(1);
}

if (!$opts['quiet']) {
    if ($opts['dry_run']) {
        echo "Пробный прогон: записей из фидов " . (int) $result['candidates'] . "\n";
        foreach (($result['items'] ?? []) as $i => $item) {
            $date = !empty($item['published']) ? date('Y-m-d H:i', (int) $item['published']) : '-';
            echo '  ' . ($i + 1) . '. [' . $item['source_title'] . ' | ' . $date . '] ' . $item['title'] . "\n";
        }
        exit(0);
    }

    echo 'Кандидатов: ' . (int) $result['candidates']
        . ', опубликовано: ' . (int) $result['published']
        . ', пропущено: ' . (int) $result['skipped'] . "\n";
    foreach (($result['items'] ?? []) as $item) {
        echo '  + [' . $item['source_title'] . '] ' . $item['line'] . "\n";
    }
    if (!empty($result['note'])) {
        echo 'Заметка: ' . $result['note'] . "\n";
    }
}

if (empty($result['ok'])) {
    fwrite(STDERR, 'Ошибка: ' . (string) ($result['error'] ?? 'неизвестно') . "\n");
    exit(1);
}

exit(0);
