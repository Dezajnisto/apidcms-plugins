# Newsline — one-line news

A plugin for sites that want news without turning into a news portal. It pulls
RSS feeds and an AI model rewrites each notable event in one or two sentences.
On the site that becomes a feed page and a homepage block.

There is no archive: lines live for the configured number of days (30 by
default) and are removed on every run.

## What it does

**On the site**

- `/novosti` page (the path is configurable): a day-by-day feed with search,
  topic filter and pagination. Every line carries date, time, tag, a source
  link (`rel="nofollow"`) and — when the event is about a catalog film — a link
  to that film's page.
- Homepage block: `{{ newsline_block(5) }}` anywhere in a theme template, or
  your own markup over `{{ newsline_latest(5) }}`.
- Header link: `{{ newsline_page_url() }}` returns the section URL.

**In the admin**

- **Newsline** section: latest lines with delete, run log, a "Run now" button,
  feed list and model key status.
- Settings live on the regular plugin screen (Plugins → Newsline → Settings).

**Scheduled**

```bash
php plugins/newsline/bin/fetch.php            # one run
php plugins/newsline/bin/fetch.php --dry-run  # only show what the feeds returned
php plugins/newsline/bin/fetch.php --limit=20 # consider at most 20 items
```

A single crontab line a day is enough:

```
17 8 * * * cd /path/to/site/public_html && php plugins/newsline/bin/fetch.php --quiet
```

## How the model turns news into lines

Items published inside the freshness window (48 hours by default) are numbered
and sent to the model in one batch. It replies with JSON: for each line the
item numbers, the text, a tag and (if recognised) a film slug. Anything that
fails the rules never reaches the feed and is marked as processed, so the same
URL is never sent twice.

The rules live in the prompt (editable in settings):

- 1–2 sentences, under the length limit, no emoji, no clickbait;
- facts from the headline and summary only: anything doubtful is skipped;
- film topics only: releases, trailers, casting, production, festivals, awards,
  box office, anniversaries, industry. Celebrity gossip, music, politics — out;
- several sources covering one event are merged into a single line;
- em dashes become hyphens, over-long lines are dropped.

The key and model come from the site AI assistant settings
(`system_settings.ai_api_key`, `ai_model`). The plugin needs no key of its own:
without one the run fails with a message saying where to set it.

## Linking to the site catalog

The plugin knows nothing about films or their URLs. The site answers via the
`newsline.films` filter:

```php
$pm->addFilter('newsline.films', function ($films) {
    $films[] = ['slug' => 'the-matrix', 'title' => 'The Matrix', 'year' => 1999];
    return $films;
});
```

The model receives the list (up to 100 films) and sets `slug` only on an exact
title match. The film page URL pattern is a setting (`film_url_pattern`,
default `/film/{slug}`).

## Settings

Admin → Plugins → Newsline → Settings. Values are stored in `plugin_settings`.

| Setting | Meaning |
|---|---|
| Page path | `novosti` → `/novosti` |
| Page title and intro | what visitors see in the section header |
| RSS feeds | one per line as `Title \| url`, or just a url |
| Topics | the tag list the model picks from |
| Prompt | placeholders `{max_chars}`, `{topics}` |
| Max line length | longer lines are dropped |
| Lines per run | upper bound of new lines in one run |
| Items per run | how many fresh items are sent to the model |
| Items per feed | keeps one long feed from crowding out the rest |
| Freshness window, hours | older items are ignored |
| Retention, days | no archive beyond this |
| Film page URL | `film_url_pattern` |
| Model | empty — use the AI assistant model |
| Timezone | used for dates and the freshness window |

## Tables

| Table | What |
|---|---|
| `plugin_newsline` | lines: `url` (UNIQUE), `line`, `tag`, `film_slug`, `published_at`, `status` (`published`/`skipped`) |
| `plugin_newsline_run` | run log: when, candidates, lines, skips, error |

`skipped` rows are processed but unpublished items (not film news, duplicate
event, over the limit). They exist for deduplication only and age out together
with everything else.
