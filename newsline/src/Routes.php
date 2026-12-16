<?php
/**
 * Публичные адреса плагина: страница новостей, её стили и скрипт.
 *
 * Страница живёт по пути из настройки page_path (по умолчанию /novosti).
 * Адресов отдельных новостей нет: строка - не материал, на страницу она не
 * тянет, а в индекс должен попасть только раздел.
 */

namespace Plugins\Newsline;

class Routes
{
    /** @return bool обработан ли запрос (тогда вызывающий делает exit) */
    public static function handle(string $path): bool
    {
        $path = trim($path, '/');
        $settings = new Settings();

        if ($path === 'newsline/css') {
            self::asset('newsline.css', 'text/css; charset=utf-8');
            return true;
        }

        $pagePath = trim($settings->pagePath(), '/');

        $rest = null;
        if ($path === $pagePath) {
            $rest = '';
        } elseif (strpos($path, $pagePath . '/page/') === 0) {
            $rest = substr($path, strlen($pagePath) + strlen('/'));
        }

        if ($rest === null) {
            return false;
        }

        self::page($rest, $settings);
        return true;
    }

    private static function page(string $rest, Settings $settings): void
    {
        $db = \Core\PluginManager::getInstance()->getDatabase();
        $store = new Store($db, $settings);

        // /novosti/page/N - номер страницы из пути; ?page=N - тоже понимаем
        $page = 1;
        if (preg_match('~^page/(\d+)$~', $rest, $m)) {
            $page = max(1, (int) $m[1]);
        } elseif ($rest !== '') {
            self::notFound('Страница не найдена');
            return;
        }
        if (isset($_GET['page'])) {
            $page = max(1, (int) $_GET['page']);
        }

        $tag = mb_strtolower(trim((string) ($_GET['tag'] ?? '')));
        $q = trim((string) ($_GET['q'] ?? ''));

        $result = $store->query([
            'tag' => $tag,
            'q' => $q,
            'page' => $page,
            'per_page' => 30,
        ]);

        if ($page > 1 && $page > max(1, $result['pages'])) {
            self::notFound('Страница не найдена');
            return;
        }

        $items = [];
        foreach ($result['items'] as $row) {
            $items[] = Store::present($row, $settings);
        }

        // Группируем по дням: в шаблоне лента идёт как «17 декабря» + строки
        $days = [];
        foreach ($items as $item) {
            $key = $item['day'];
            if (!isset($days[$key])) {
                $days[$key] = ['day' => $key, 'label' => $item['day_label'], 'items' => []];
            }
            $days[$key]['items'][] = $item;
        }

        $base = $settings->pageUrl();

        // Ссылки фильтров: текущий tag снимает повторный клик по нему
        $carry = [];
        if ($q !== '') {
            $carry['q'] = $q;
        }
        if ($tag !== '') {
            $carry['tag'] = $tag;
        }

        $tagChips = [];
        foreach ($result['tags'] as $t => $count) {
            $t = (string) $t;
            $params = $carry;
            if ($t === $tag) {
                unset($params['tag']);
            } else {
                $params['tag'] = $t;
            }
            $tagChips[] = [
                'tag' => $t,
                'count' => (int) $count,
                'active' => $t === $tag,
                'url' => $base . ($params ? '?' . http_build_query($params) : ''),
            ];
        }

        // Пагинация: путь + остальные фильтры в query, как у каталогов сайта
        $queryPrefix = $carry ? http_build_query($carry) : '';

        $title = (string) $settings->get('page_title', 'Кино одной строкой');
        $intro = (string) $settings->get('page_intro', '');

        $pageHeading = $title;
        if ($page > 1) {
            $pageHeading .= ' - страница ' . $page;
        }

        $description = trim(strip_tags($intro)) !== ''
            ? trim(strip_tags($intro))
            : 'Короткие новости о кино: одно событие - одна строка.';

        // Выборки с фильтром и пустой раздел поисковикам не нужны: в индекс
        // идёт только сама лента. Заголовок работает на любой теме - он не
        // зависит от того, есть ли в base.html.twig блок для meta-тегов.
        if ($tag !== '' || $q !== '' || $result['total'] === 0) {
            header('X-Robots-Tag: noindex, follow');
        }

        Render::page('@newsline/page.html.twig', [
            'title' => $pageHeading,
            'description' => $description,
            'page_heading' => $title,
            'page_intro' => $intro,
            'base_url' => $base,
            'days' => array_values($days),
            'items_count' => $result['total'],
            'tag' => $tag,
            'q' => $q,
            'tag_chips' => $tagChips,
            'current_page' => $result['page'],
            'total_pages' => $result['pages'],
            'query_prefix' => $queryPrefix,
            'last_run' => $store->lastRun(),
        ]);
    }

    private static function notFound(string $title): void
    {
        Render::page('@newsline/404.html.twig', [
            'title' => $title,
            'description' => $title,
            'base_url' => (new Settings())->pageUrl(),
        ], 404);
    }

    private static function asset(string $file, string $mime): void
    {
        $full = dirname(__DIR__) . '/assets/' . $file;

        if (!is_file($full)) {
            http_response_code(404);
            exit;
        }

        $etag = '"' . md5((string) filemtime($full) . filesize($full)) . '"';
        header('Content-Type: ' . $mime);
        header('Cache-Control: public, max-age=86400');
        header('ETag: ' . $etag);

        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }

        header('Content-Length: ' . filesize($full));
        readfile($full);
        exit;
    }
}
