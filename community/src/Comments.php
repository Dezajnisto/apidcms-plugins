<?php
/**
 * Комментарии к страницам сайта.
 *
 * Тема создаётся не при просмотре страницы, а при первом комментарии: иначе
 * каждый заход на каждую страницу писал бы строку в БД, а админка показывала
 * бы сотни пустых тем. Пока комментариев нет, блок рисует пустое состояние
 * и форму — этого достаточно, чтобы тема появилась в момент отправки.
 */

namespace Plugins\Community;

class Comments
{
    /** Маркер начала блока: по нему проверяем, попал ли блок на страницу. */
    public const MARKER = '<!--apc-comments-->';

    private Store $store;
    private Settings $settings;
    private Guard $guard;

    public function __construct(?Store $store = null)
    {
        $this->store = $store ?? new Store();
        $this->settings = $this->store->settings();
        $this->guard = new Guard($this->store);
    }

    /**
     * Что за страница сейчас рендерится и можно ли под ней комментировать.
     *
     * Определяем по данным, а не по имени шаблона: у тем бывают свои шаблоны
     * страниц (kontakty.html.twig и т. п.), и жёсткий список имён ломался бы на
     * каждом сайте. Ключи page/post в этом ядре передаются только при рендере
     * одной страницы или одной записи — списки и поиск их не передают.
     *
     * @return array{code:string,subject:string}|null
     */
    public static function target(array $data, string $template): ?array
    {
        // главную не комментируем: там обычно лендинг, а не статья
        if (!empty($data['is_home'])) {
            return null;
        }

        if (!empty($data['page']['id'])) {
            return [
                'code' => 'page:' . (int) $data['page']['id'],
                'subject' => (string) ($data['page']['title'] ?? 'Страница'),
            ];
        }

        if (!empty($data['post']['id'])) {
            return [
                'code' => 'item:posts:' . (int) $data['post']['id'],
                'subject' => (string) ($data['post']['title'] ?? 'Запись'),
            ];
        }

        // Динамическая запись: пост блога, товар, промт в каталоге. Имя таблицы
        // приходит в nav_item->source_table — по нему и строим код, иначе темы
        // разных разделов с одинаковыми id слиплись бы в одну.
        if (!empty($data['item']['id'])) {
            $table = self::sourceTable($data);
            if ($table === '') {
                return null;
            }

            $item = $data['item'];
            return [
                'code' => 'item:' . $table . ':' . (int) $item['id'],
                'subject' => (string) ($item['title'] ?? $item['name'] ?? 'Запись'),
            ];
        }

        return null;
    }

    /** Имя таблицы раздела из nav_item (объект NavigationItem или массив). */
    private static function sourceTable(array $data): string
    {
        $nav = $data['nav_item'] ?? null;

        $table = '';
        if (is_object($nav)) {
            $table = (string) ($nav->source_table ?? '');
        } elseif (is_array($nav)) {
            $table = (string) ($nav['source_table'] ?? '');
        }

        // в шаблон попадает только проверенное имя: оно идёт в SQL-запрос
        return preg_match('/^[a-z0-9_]+$/i', $table) ? $table : '';
    }

    public function enabled(): bool
    {
        return $this->settings->bool('comments_enabled', true);
    }

    public function excluded(): bool
    {
        $path = '/' . trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');

        foreach ($this->settings->excludedPaths() as $excluded) {
            if ($path === $excluded || strpos($path . '/', $excluded . '/') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Блок, отрисованный в текущем запросе.
     *
     * front.render отдаёт данные шаблону, а готовый HTML появляется позже —
     * поэтому блок запоминаем и на front.output проверяем, доехал ли он
     * до страницы. Если шаблон темы печатает контент не как page.content
     * (каталог, карточка товара), блок туда не попал — вставляем его в конец
     * <main>, иначе комментарии просто не покажутся.
     */
    private static ?string $rendered = null;

    public static function remember(string $html): void
    {
        self::$rendered = $html;
    }

    public static function rendered(): ?string
    {
        return self::$rendered;
    }

    /** Куда ставить блок: auto | content | end (настройка comments_position). */
    public function position(): string
    {
        $value = (string) $this->settings->get('comments_position', 'auto');
        return in_array($value, ['auto', 'content', 'end'], true) ? $value : 'auto';
    }

    /** HTML блока комментариев для вставки под текстом страницы. */
    public function block(string $code, string $subject): string
    {
        $channel = $this->store->commentsChannel();
        if (!$channel) {
            return '';
        }

        $topic = $this->store->topicByEmbed($code, (int) $channel['id']);

        $page = max(1, (int) ($_GET['cpage'] ?? 1));
        $perPage = max(5, $this->settings->int('comments_per_page', 30));

        $posts = ['items' => [], 'total' => 0];
        if ($topic) {
            $posts = $this->store->posts(
                (int) $topic['id'],
                $page,
                $perPage,
                true,
                $this->guard->userId()
            );
        }

        $deny = $this->guard->denyReason($channel);

        // Маркер нужен, чтобы на front.output точно знать: блок уже на
        // странице (шаблон его напечатал) или его надо добавить самим.
        $html = Render::fragment('@community/comments.html.twig', [
            'code' => $code,
            'subject' => $subject,
            'channel' => $channel,
            'topic' => $topic,
            'posts' => $posts['items'],
            'total' => $posts['total'],
            'page' => $page,
            'per_page' => $perPage,
            'pages' => max(1, (int) ceil($posts['total'] / $perPage)),
            'can_post' => $deny === '',
            'deny' => $deny,
            'user' => $this->guard->user(),
            'csrf' => Csrf::field(),
            'flash' => Flash::take(),
            'uploads' => $this->settings->bool('uploads_enabled', true),
            'upload_max' => $this->settings->int('upload_max_mb', 5),
            'require_consent' => $this->settings->bool('require_consent', false),
            'require_publish_consent' => $this->settings->bool('require_publish_consent', false),
            'consent_url' => (string) $this->settings->get('consent_url', '/consent'),
            'consent_publication_url' => (string) $this->settings->get('consent_publication_url', '/consent-publication'),
            'consent_version' => (string) $this->settings->get('consent_version', '2026-12-14'),
            'return_to' => (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH),
        ]);

        return $html === '' ? '' : self::MARKER . $html;
    }

    /**
     * POST /community/reply — новый комментарий к странице.
     * Ответ всегда редиректом: обновление страницы не должно отправлять второй раз.
     */
    public function reply(): void
    {
        $returnTo = $this->safeReturn((string) ($_POST['return_to'] ?? '/'));
        $code = trim((string) ($_POST['embed_code'] ?? ''));
        $subject = trim((string) ($_POST['subject'] ?? 'Страница'));

        if (!Csrf::valid($_POST['_csrf'] ?? '')) {
            $this->back($returnTo, 'error', 'Форма устарела. Обновите страницу и отправьте ещё раз.');
        }

        $channel = $this->store->commentsChannel();
        if (!$channel) {
            $this->back($returnTo, 'error', 'Комментарии не настроены.');
        }

        $deny = $this->guard->denyReason($channel);
        if ($deny !== '') {
            $this->back($returnTo, 'error', $deny);
        }

        if ($this->settings->bool('require_consent', false) && empty($_POST['pd_consent'])) {
            $this->back($returnTo, 'error', 'Поставьте галочку согласия на обработку персональных данных.');
        }
        if ($this->settings->bool('require_publish_consent', false) && empty($_POST['publish_consent'])) {
            $this->back($returnTo, 'error', 'Поставьте галочку согласия на публикацию имени и текста сообщения.');
        }

        $content = trim((string) ($_POST['content'] ?? ''));
        if ($content === '') {
            $this->back($returnTo, 'error', 'Пустое сообщение.');
        }

        $user = $this->guard->user();
        $guestName = '';
        $guestEmail = '';

        if ($user === null) {
            $guestName = trim((string) ($_POST['guest_name'] ?? ''));
            $guestEmail = trim((string) ($_POST['guest_email'] ?? ''));

            if (mb_strlen($guestName) < 2) {
                $this->back($returnTo, 'error', 'Представьтесь, пожалуйста: имя нужно для ответа.');
            }
            if ($guestEmail !== '' && !filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) {
                $this->back($returnTo, 'error', 'Почта выглядит неправильно.');
            }
        }

        // гости всегда через проверку, даже если канал не модерируется
        $moderated = (int) $channel['is_moderated'] === 1 || $user === null;

        $antispam = new Antispam($this->store);
        $verdict = $antispam->check('post', $content, $antispam->ipHash(), $moderated);

        if ($verdict['status'] === 'rejected') {
            $this->back($returnTo, 'error', $verdict['error']);
        }
        if ($verdict['status'] === 'spam') {
            $this->back($returnTo, 'error', 'Сообщение похоже на спам и не отправлено.');
        }

        $topic = $this->store->ensureEmbedTopic($code, (int) $channel['id'], $subject);
        if (!$topic) {
            $this->back($returnTo, 'error', 'Не удалось открыть обсуждение. Попробуйте позже.');
        }

        $postId = $this->store->addPost([
            'topic_id' => (int) $topic['id'],
            'user_id' => $user['id'] ?? 0,
            'guest_name' => $guestName,
            'guest_email' => $guestEmail,
            'parent_id' => (int) ($_POST['parent_id'] ?? 0),
            'content' => $content,
            'content_html' => Markdown::toHtml($content),
            'status' => $verdict['status'],
            'count_links' => Markdown::linkCount($content),
            'ip_hash' => $antispam->ipHash(),
        ]);

        if (!empty($_POST['pd_consent']) || !empty($_POST['publish_consent'])) {
            $ver = (string) ($_POST['consent_version'] ?? $this->settings->get('consent_version', '2026-12-14'));
            self::logConsent('comment', $postId, $ver);
        }

        if ($verdict['status'] === 'published') {
            (new Notify($this->store))->aboutReply((int) $topic['id'], $postId, $user);
            $this->back($returnTo, 'ok', 'Спасибо! Комментарий опубликован.');
        }

        $this->back($returnTo, 'ok', 'Спасибо! Комментарий появится после проверки.');
    }

    private static function logConsent(string $action, int $id, string $version): void
    {
        $version = preg_replace('/[^a-zA-Z0-9._-]/', '', $version) ?: 'unknown';
        $base = defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 3) . '/storage';
        $dir = $base . '/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $line = date('Y-m-d H:i:s') . ' | ' . ($_SERVER['REMOTE_ADDR'] ?? '-') . ' | community_' . $action
            . ' | id=' . $id . ' | form=' . $action . ' | consent_version=' . $version . ' | '
            . substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? '-'), 0, 100) . PHP_EOL;
        @file_put_contents($dir . '/pd_consent.log', $line, FILE_APPEND | LOCK_EX);
    }

    private function back(string $to, string $type, string $text): void
    {
        Flash::set($type, $text);
        header('Location: ' . $to . '#comments', true, 302);
        exit;
    }

    /** Куда возвращать: только свой сайт и только путь, без чужих доменов. */
    private function safeReturn(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path[0] !== '/') {
            return '/';
        }
        if (strpos($path, '//') === 0) {
            return '/';
        }
        return $path;
    }
}
