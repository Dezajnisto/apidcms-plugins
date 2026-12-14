# Newsletter Subscription — Signup Form & Subscriber Intake

A plugin for [apidcms](https://apidcms.ru): a newsletter signup block for site
pages and intake of email addresses into a [Listmonk](https://listmonk.app/)
list.

## Why

Collecting an audience on your own site beats relying on social networks only:
the address stays with you and can be used for newsletters. The plugin covers
the plumbing: the form, validation, anti-spam and hand-off to Listmonk.

## What it does

- **Block on a page** — one line in a theme template: `{{ subscribe_form() }}`.
  Title, text, button label, email placeholder and consent line are configured
  in the admin panel (Plugins → Subscription).
- **`POST /subscribe` endpoint** — validates the email, catches bots (honeypot),
  rate-limits attempts per IP (10 per hour) and sends the address to the
  Listmonk public API (`/api/public/subscription`) for the configured list.
- **Double opt-in** — controlled by the Listmonk list setting (`optin: double`).
  Until the address is confirmed by email, the person is not a subscriber.
- **Attempt log** in the `plugin_subscribe_log` table: time, address, status and
  the error message if Listmonk rejected it.

## Installation

1. Copy the `subscribe/` directory into `public_html/plugins/`.
2. Enable the plugin in the admin panel (Plugins → Subscription) and fill in:
   - **Listmonk API URL** — API root, e.g. `https://send.example.com`
     (no trailing slash);
   - **List UUID** — the list to subscribe to (shown in the list settings in
     Listmonk);
   - the block texts and privacy policy link.
3. Insert into a theme template where the block should appear:

   ```twig
   {{ subscribe_form() }}
   ```

   Until the API URL and list UUID are set, the function returns an empty string
   and no block is rendered.

## Settings

| Key | Meaning |
|---|---|
| `api_url` | Listmonk API root |
| `list_uuid` | Subscriber list UUID |
| `title` | Block heading |
| `text` | Text under the heading |
| `button` | Button label |
| `placeholder` | Email field placeholder |
| `success_text` | Text shown after a successful signup |
| `consent_note` | Start of the consent sentence |
| `privacy_label` | Link text for the privacy policy |
| `privacy_url` | Privacy policy URL |

Values are stored in the `plugin_settings` table (core 2.7.0+); `plugin.json`
holds only the schema and defaults.

## Requirements

- Core 2.8.0 or newer (`front.router.before`, `twig.init`, `db.migrate` hooks).
- No external dependencies: PHP 8.1+, SQLite, standard PHP streams.
- The server must be able to reach the Listmonk URL (usually local or own domain).

## What it does not do

It does not send newsletters or store the subscriber list — that is Listmonk's
job. It does not replace personal data consent: the privacy policy line must be
aligned with your actual policy and local law.
