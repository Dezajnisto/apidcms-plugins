<?php
/**
 * Рендер страницы новостей в теме сайта.
 *
 * Как и у community: FrontController держит Twig приватно, поэтому ссылку на
 * него (и на контроллер) забираем в хуке twig.init - он срабатывает раньше
 * front.router.before. Шаблоны плагина наследуют base.html.twig темы, так
 * что страница выглядит обычной страницей сайта.
 */

namespace Plugins\Newsline;

class Render
{
    private static $twig = null;
    private static $fc = null;

    public static function bind($fc, $twig): void
    {
        self::$twig = $twig;
        self::$fc = $fc;
    }

    public static function ready(): bool
    {
        return self::$twig !== null && self::$fc !== null;
    }

    public static function page(string $template, array $data = [], int $status = 200): void
    {
        if ($status !== 200) {
            http_response_code($status);
        }

        $html = self::html($template, array_merge(self::withBase($data), $data));

        // Своя страница рендерится мимо FrontController::render, значит
        // front.output сам не сработает - а на нём стили плагина и чужие
        // подписчики (метрика, чат). Пропускаем так же, как ядро.
        try {
            $pm = \Core\PluginManager::getInstance();
            $html = $pm->applyFilters('front.output', $html, self::$fc);
        } catch (\Throwable $e) {
            // плагин работает и без остальных подписчиков
        }

        echo $html;
    }

    /** Кусок разметки: блок на главной или в любом месте шаблона темы. */
    public static function fragment(string $template, array $data = []): string
    {
        return self::html($template, $data);
    }

    public static function html(string $template, array $data): string
    {
        if (!self::ready()) {
            return '';
        }

        try {
            return (string) self::$twig->render($template, $data);
        } catch (\Throwable $e) {
            error_log('newsline: шаблон ' . $template . ' - ' . $e->getMessage());
            return '';
        }
    }

    /** Переменные, которые тема ждёт от FrontController::render(). */
    private static function withBase(array $data): array
    {
        $fc = self::$fc;
        $rawPath = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');

        $icon = ['href' => '', 'type' => '', 'generated' => false, 'theme' => null];
        try {
            $icon = $fc->siteIcon();
        } catch (\Throwable $e) {
            // без иконки страница тоже отдаётся
        }

        $siteTitle = trim((string) ($fc->getSetting('site_title') ?: ''));
        $titleSuffix = ($siteTitle === '' || $siteTitle === 'Мой сайт') ? '' : $siteTitle;

        $base = [
            '_GET' => $_GET,
            'navigation' => $fc->getNavigation(),
            'title_suffix' => $titleSuffix,
            'site_title' => $siteTitle !== '' ? $siteTitle : 'Мой сайт',
            'site_description' => $fc->getSetting('site_description') ?: '',
            'site_icon' => $icon,
            'custom_css' => $fc->getSetting('custom_css') ?: '',
            'css_version' => $fc->getSetting('custom_css_version') ?: '1',
            'site_lang' => 'ru',
            'current_path' => $rawPath,
            'session' => new \Core\SessionProxy(),
        ];

        return array_merge($base, $data);
    }
}
