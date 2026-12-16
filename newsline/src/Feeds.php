<?php
/**
 * Чтение RSS и Atom без внешних зависимостей.
 *
 * Фиды приходят разные: с CDATA, с HTML внутри описания, в windows-1251,
 * с pubDate в RFC822 и с updated в ISO. Всё это сводится к одному виду:
 * адрес, заголовок, короткий текст, дата (timestamp), источник.
 */

namespace Plugins\Newsline;

class Feeds
{
    /** Сколько знаков описания оставляем модели: дальше идёт вода и реклама. */
    private const SUMMARY_LIMIT = 600;

    /**
     * Забрать ленту и вернуть записи от свежих к старым.
     *
     * @return array<int, array{url:string,title:string,summary:string,published:int,source_title:string}>
     */
    public static function fetch(string $url, string $sourceTitle, int $timeout = 15): array
    {
        $body = self::download($url, $timeout);
        if ($body === '') {
            return [];
        }

        $items = self::parse($body, $url);
        foreach ($items as &$item) {
            $item['source_title'] = $sourceTitle;
        }
        unset($item);

        usort($items, function ($a, $b) {
            return ($b['published'] ?? 0) <=> ($a['published'] ?? 0);
        });

        return $items;
    }

    private static function download(string $url, int $timeout): string
    {
        if (!preg_match('~^https?://~i', $url)) {
            return '';
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; apidcms-newsline/1.0; +https://apidcms.ru)',
            CURLOPT_HTTPHEADER => ['Accept: application/rss+xml, application/atom+xml, application/xml, text/xml, */*'],
            // Ленты бывают по 5 МБ; всё, что больше, нам не нужно
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => function ($resource, $downloadSize, $downloaded) {
                return $downloaded > 5 * 1024 * 1024 ? 1 : 0;
            },
        ]);

        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if (!is_string($body) || $body === '') {
            error_log('newsline: фид ' . $url . ' не получен - ' . ($error !== '' ? $error : 'HTTP ' . $code));
            return '';
        }
        if ($code < 200 || $code >= 300) {
            error_log('newsline: фид ' . $url . ' ответил HTTP ' . $code);
            return '';
        }

        return $body;
    }

    /**
     * Разобрать тело ленты: RSS 2.0, RDF/RSS 1.0 или Atom.
     *
     * @return array<int, array{url:string,title:string,summary:string,published:int}>
     */
    public static function parse(string $body, string $feedUrl = ''): array
    {
        $body = ltrim($body, "\xEF\xBB\xBF \t\r\n");

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            return [];
        }

        $out = [];

        // RSS 2.0 / RSS 1.0 (RDF): записи в item, канал в channel
        if (isset($xml->channel)) {
            foreach ($xml->channel->item as $item) {
                $row = self::fromItem($item);
                if ($row !== null) {
                    $out[] = $row;
                }
            }
        } elseif (isset($xml->item)) {
            // RSS 1.0: <item> рядом с <channel> в корне
            foreach ($xml->item as $item) {
                $row = self::fromItem($item);
                if ($row !== null) {
                    $out[] = $row;
                }
            }
        }

        // Atom: записи в entry
        if (!$out && isset($xml->entry)) {
            $ns = $xml->getNamespaces(true);
            foreach ($xml->entry as $entry) {
                $row = self::fromEntry($entry, $ns);
                if ($row !== null) {
                    $out[] = $row;
                }
            }
        }

        // Совсем экзотика: <item> в любом месте документа
        if (!$out) {
            $found = $xml->xpath('//*[local-name()="item"]') ?: [];
            foreach ($found as $item) {
                $row = self::fromItem($item);
                if ($row !== null) {
                    $out[] = $row;
                }
            }
        }

        // Дубль по адресу внутри одной ленты
        $seen = [];
        $out = array_values(array_filter($out, function ($row) use (&$seen) {
            if (isset($seen[$row['url']])) {
                return false;
            }
            $seen[$row['url']] = true;
            return true;
        }));

        return $out;
    }

    /** @return array{url:string,title:string,summary:string,published:int}|null */
    private static function fromItem(\SimpleXMLElement $item): ?array
    {
        $title = self::clean((string) ($item->title ?? ''));
        $link = trim((string) ($item->link ?? ''));
        if ($link === '') {
            // Некоторые ленты отдают адрес в guid с isPermaLink="true"
            $guid = (string) ($item->guid ?? '');
            if (preg_match('~^https?://~i', $guid)) {
                $link = $guid;
            }
        }

        if ($link === '' || $title === '') {
            return null;
        }

        $summary = '';
        $namespaces = $item->getNamespaces(true);
        if (isset($namespaces['content'])) {
            $content = $item->children($namespaces['content']);
            $summary = (string) ($content->encoded ?? '');
        }
        if ($summary === '') {
            $summary = (string) ($item->description ?? '');
        }

        $published = 0;
        foreach (['pubDate', 'published', 'updated', 'date'] as $field) {
            if (isset($item->$field) && trim((string) $item->$field) !== '') {
                $published = (int) strtotime(trim((string) $item->$field));
                if ($published > 0) {
                    break;
                }
            }
        }

        return [
            'url' => $link,
            'title' => $title,
            'summary' => self::summary($summary),
            'published' => $published,
        ];
    }

    /**
     * @param array<string,\SimpleXMLElement> $ns
     * @return array{url:string,title:string,summary:string,published:int}|null
     */
    private static function fromEntry(\SimpleXMLElement $entry, array $ns): ?array
    {
        $title = self::clean((string) ($entry->title ?? ''));

        $link = '';
        foreach ($entry->link as $l) {
            $attrs = $l->attributes();
            $href = (string) ($attrs['href'] ?? '');
            $rel = (string) ($attrs['rel'] ?? 'alternate');
            if ($href !== '' && ($rel === '' || $rel === 'alternate')) {
                $link = $href;
                break;
            }
        }

        if ($link === '' || $title === '') {
            return null;
        }

        $summary = (string) ($entry->summary ?? '');
        if ($summary === '') {
            $summary = (string) ($entry->content ?? '');
        }

        $published = 0;
        foreach (['published', 'updated'] as $field) {
            if (isset($entry->$field) && trim((string) $entry->$field) !== '') {
                $published = (int) strtotime(trim((string) $entry->$field));
                if ($published > 0) {
                    break;
                }
            }
        }

        return [
            'url' => $link,
            'title' => $title,
            'summary' => self::summary($summary),
            'published' => $published,
        ];
    }

    /** Заголовок: без тегов, сущностей и лишних пробелов. */
    private static function clean(string $text): string
    {
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~\s+~u', ' ', $text) ?? $text;
        return trim($text);
    }

    /** Описание: чистый текст, не длиннее SUMMARY_LIMIT знаков. */
    private static function summary(string $html): string
    {
        if ($html === '') {
            return '';
        }

        // Картинки и скрипты не несут смысла, но занимают лимит знаков
        $html = preg_replace('~<(script|style|figure|img|iframe)[^>]*>.*?</\1>~is', ' ', $html) ?? $html;
        $html = preg_replace('~<br\s*/?>|</p>~i', "\n", $html) ?? $html;
        $text = self::clean($html);
        $text = trim(preg_replace("~[ \t]*\n[ \t]*~", "\n", $text) ?? $text);

        if (mb_strlen($text) > self::SUMMARY_LIMIT) {
            $text = rtrim(mb_substr($text, 0, self::SUMMARY_LIMIT)) . '…';
        }

        return $text;
    }
}
