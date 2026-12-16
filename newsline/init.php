<?php
/**
 * Плагин «Новости одной строкой» — init.php
 *
 * Собирает RSS-фиды, модель пересказывает событие в одну-две фразы,
 * на сайте - страница со лентой (по умолчанию /novosti) и блок для главной.
 * Архива нет: строки старше настроенного срока удаляются при каждом прогоне.
 *
 * Хуки:
 *   db.migrate             — таблицы plugin_newsline и plugin_newsline_run
 *   twig.init              — шаблоны плагина в теме, функции newsline_*
 *   front.router.before    — страница /novosti, /newsline/css
 *   front.output           — стили плагина
 *   newsline.films         — (фильтр) сайт отдаёт свои фильмы для привязки ссылок
 *   admin.routes           — /newsline, /newsline/run, /newsline/delete
 *   admin.menu             — пункт меню
 *   admin.twig.init        — шаблоны админки
 *   admin.current_section  — подсветка пункта меню
 *
 * Прогон по расписанию: php plugins/newsline/bin/fetch.php (cron раз в день).
 */

use Core\PluginManager;
use Plugins\Newsline\Render;
use Plugins\Newsline\Routes;
use Plugins\Newsline\Settings;
use Plugins\Newsline\Store;
use Twig\TwigFunction;

$pm = PluginManager::getInstance();
$pluginDir = __DIR__;

// === Автозагрузка классов плагина ===

spl_autoload_register(function ($class) use ($pluginDir) {
    $prefix = 'Plugins\\Newsline\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $candidates = [
        $pluginDir . '/src/' . str_replace('\\', '/', $relative) . '.php',
        $pluginDir . '/controllers/' . str_replace('\\', '/', $relative) . '.php',
    ];

    foreach ($candidates as $file) {
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});

// === Миграции ===

$pm->addAction('db.migrate', function ($db) use ($pluginDir) {
    $files = glob($pluginDir . '/migrations/*.sql') ?: [];
    sort($files);

    foreach ($files as $file) {
        $sql = (string) file_get_contents($file);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            try {
                $db->exec($statement);
            } catch (\Throwable $e) {
                error_log('newsline: миграция ' . basename($file) . ' не применилась - ' . $e->getMessage());
            }
        }
    }
}, 10, 'newsline');

// Плагин мог быть включён на уже работающем сайте, без прогона db.migrate
try {
    $db = $pm->getDatabase();
    if ($db) {
        $exists = $db->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'plugin_newsline'"
        )->fetch();
        if (!$exists) {
            $pm->doAction('db.migrate', $db);
        }
    }
} catch (\Throwable $e) {
    error_log('newsline: инициализация не удалась - ' . $e->getMessage());
}

// === Twig: шаблоны и функции ===

$pm->addAction('twig.init', function ($fc, $twig) use ($pluginDir) {
    $loader = $twig->getLoader();
    if ($loader instanceof \Twig\Loader\FilesystemLoader) {
        $loader->addPath($pluginDir . '/views', 'newsline');
    }

    // FrontController держит Twig приватно - запоминаем ссылку, чтобы
    // страница плагина рендерилась в теме сайта (наследуя base.html.twig)
    Render::bind($fc, $twig);

    // Строки для своего блока в шаблоне темы:
    // {% for item in newsline_latest(5) %} ... {% endfor %}
    $twig->addFunction(new TwigFunction('newsline_latest', function ($limit = 5) {
        try {
            $db = PluginManager::getInstance()->getDatabase();
            $settings = new Settings();
            $rows = (new Store($db, $settings))->latest((int) $limit);
            $out = [];
            foreach ($rows as $row) {
                $out[] = Store::present($row, $settings);
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('newsline: newsline_latest - ' . $e->getMessage());
            return [];
        }
    }));

    // Адрес страницы новостей (из настройки page_path)
    $twig->addFunction(new TwigFunction('newsline_page_url', function () {
        return (new Settings())->pageUrl();
    }));

    // Готовый блок одной строкой: {{ newsline_block(5) }}
    $twig->addFunction(new TwigFunction('newsline_block', function ($limit = 5, $heading = '') {
        try {
            $db = PluginManager::getInstance()->getDatabase();
            $settings = new Settings();
            $rows = (new Store($db, $settings))->latest((int) $limit);
            $items = [];
            foreach ($rows as $row) {
                $items[] = Store::present($row, $settings);
            }
            if (!$items) {
                return '';
            }
            return Render::fragment('@newsline/block.html.twig', [
                'items' => $items,
                'heading' => (string) $heading,
                'base_url' => $settings->pageUrl(),
            ]);
        } catch (\Throwable $e) {
            error_log('newsline: newsline_block - ' . $e->getMessage());
            return '';
        }
    }, ['is_safe' => ['html']]));
}, 10, 'newsline');

// === Публичные маршруты ===

$pm->addAction('front.router.before', function ($path, $fc) {
    if (Routes::handle((string) $path)) {
        exit;
    }
}, 20, 'newsline');

// === Стили плагина ===

$pm->addFilter('front.output', function ($html) use ($pluginDir) {
    if (!is_string($html) || $html === '' || strpos($html, 'apidcms-newsline') !== false) {
        return $html;
    }

    $stamp = (string) @filemtime($pluginDir . '/assets/newsline.css');
    $version = substr(md5($stamp), 0, 8);

    $snippet = '<link rel="stylesheet" href="/newsline/css?v=' . $version . '"><!-- apidcms-newsline -->';

    if (stripos($html, '</head>') !== false) {
        return preg_replace('~</head>~i', $snippet . '</head>', $html, 1) ?? $html;
    }

    return $html;
}, 10, 'newsline');

// === Админка ===

$pm->addAction('admin.routes', function ($app) {
    $app->addRoute('/newsline', 'Plugins\\Newsline\\AdminNewslineController', 'index');
    $app->addRoute('/newsline/run', 'Plugins\\Newsline\\AdminNewslineController', 'run');
    $app->addRoute('/newsline/delete/{id}', 'Plugins\\Newsline\\AdminNewslineController', 'delete');
}, 10, 'newsline');

$pm->addFilter('admin.menu', function ($items) {
    $count = 0;
    try {
        $db = PluginManager::getInstance()->getDatabase();
        if ($db) {
            $count = (new Store($db, new Settings()))->countPublished();
        }
    } catch (\Throwable $e) {
        $count = 0;
    }

    $items[] = [
        'title' => 'Новости одной строкой' . ($count > 0 ? ' (' . $count . ')' : ''),
        'url' => '/newsline',
        'icon' => 'fas fa-newspaper',
        'section' => 'newsline',
        'order' => 70,
    ];

    return $items;
}, 10, 'newsline');

$pm->addAction('admin.twig.init', function ($controller, $twig) use ($pluginDir) {
    $loader = $twig->getLoader();
    if ($loader instanceof \Twig\Loader\FilesystemLoader) {
        $loader->addPath($pluginDir . '/views', 'newsline');
    }
}, 10, 'newsline');

$pm->addFilter('admin.current_section', function ($section, $path) {
    if (strpos((string) $path, '/newsline') === 0) {
        return 'newsline';
    }
    return $section;
}, 10, 'newsline');
