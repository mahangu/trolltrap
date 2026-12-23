# Troll Trap

Troll Trap is a WordPress plugin that selectively filters and obfuscates comments based on keywords found in them — a moderation tier between `Approved` and `Unapproved` that keeps a comment visible while making its content inaccessible to readers.

> **Version: `1.0.0`** — tested across WordPress 6.5–7.2 (and nightly) on PHP 8.0–8.3. Bug reports and feedback are welcome.

Troll Trap's functionality is twofold.

## 1. Filter incoming comments automatically

The Comment Graylist under **Settings > Discussion > Troll Trap** works like WordPress' built-in Disallowed Comment Keys, checking the content, author name, URL, email, IP address and user agent of every new comment (including imports via `wp_insert_comment`). Matching normalizes HTML tag splits, HTML entities, zero-width characters, soft hyphens, and decomposed Unicode accents so simple evasion tricks fail. When a comment matches, the default Troll Trap filter — or a graduated severity ladder based on match count — is applied automatically.

![The Troll Trap and Troll Trap AI settings under Settings > Discussion](.wordpress-org/screenshot-1.png)

Ten built-in filters ship out of the box — from brand-safe moderation modes to playful obfuscation:

- **Collapse (disclosure)** — wraps the comment in an accessible `<details>` toggle with `data-nosnippet`.
- **Shadow-hide (author only)** — hides the comment from other readers and RSS feeds while keeping it visible to its original author and moderators.
- **Piglatin**, **Leetspeak**, **Mocking Case**, **uwu**, **Reverse Letters**, **ROT13**, **Disemvowel** (ASCII + Latin-1 + NFD accented vowels), and **Zalgo**.

On **WordPress 7.0+**, an optional **AI Rewrite** filter uses the built-in WordPress AI Client API (`wp_ai_client_prompt()`) to rewrite individually assigned comments in any style you describe (Klingon, Shakespearean, …) using whichever provider you have configured under **Settings > Connectors** — no API keys are stored by Troll Trap, and the system prompt instructs the model to remove slurs, threats, harassment, and PII.

A **Comment Allowlist** sits alongside the graylist for trusted emails, IPs, URLs, or author names. Each entry is matched **exactly** against its own author field (never the comment body or `User-Agent` header), and allowlisted emails belonging to registered WordPress users require authentication as that user. Authenticated moderators are exempt from automatic graylist trapping by default.

Comments already routed to **Spam** or **Trash** (for example, spam caught by **Akismet**) and non-comment types (such as WooCommerce `order_note` entries, pingbacks, and trackbacks) are left untouched. Clean comments leave zero rows in `wp_commentmeta`.

![Trapped comments obfuscated for readers, ordinary comments left untouched](.wordpress-org/screenshot-3.png)

## 2. Triage comments quickly in wp-admin

- Jump straight to the **Trapped** tab on the Comments screen (linked from the cached **Troll Trap** Dashboard widget).
- Change any comment's filter in place via AJAX with an accessible `Apply` button and `aria-live` confirmation, or graylist a repeat offender's email/IP in one click via **Graylist author**.
- Use the **Mark as Troll**, **Untrap**, and **Re-evaluate against graylist** bulk actions across multiple comments at once.

![The Troll Trap Filter column on the Comments screen](.wordpress-org/screenshot-2.png)

Trapped comments also filter **comment excerpts** (Latest Comments block / widget) and **RSS comment feeds** (`/comments/feed/`), preserve allowed HTML tags safely via `wp_html_split()`, wrap obfuscated text with WCAG-friendly moderation notices + `aria-hidden="true"` + `data-nosnippet`, and integrate with WordPress **Privacy Policy Guide** and **Personal Data Eraser** tools.

## WP-CLI

Every moderation action has a CLI equivalent for operators who prefer the command line:

```
wp trolltrap mark <comment-id> [--filter=<slug>]
wp trolltrap untrap <comment-id>
wp trolltrap reevaluate <comment-id>
wp trolltrap reevaluate --all [--batch-size=<n>]
wp trolltrap regenerate-ai <comment-id>
wp trolltrap status <comment-id> [--format=<format>]
wp trolltrap filters [--format=<format>]
wp trolltrap stats [--format=<format>]
wp trolltrap dry-run-graylist --keywords="badger,mushroom"
wp trolltrap dry-run-allowlist --keywords="trusted@example.com"
wp trolltrap export-settings [--file=trolltrap.json]
wp trolltrap import-settings --file=trolltrap.json [--dry-run]
```

`dry-run-graylist` and `dry-run-allowlist` are particularly useful for testing candidate keyword lists against existing comments before committing them to the live settings.

## Theming & Hooks

Trapped comments get extra CSS classes on the comment wrapper and inner notice elements so themes can style them distinctly:

- `trolltrap-trapped` — present on every trapped comment.
- `trolltrap-filter-<slug>` — the specific filter assigned (e.g. `trolltrap-filter-collapse`, `trolltrap-filter-disemvowel`).
- `trolltrap-ai-failed` — present when the AI rewrite exhausted its retries; the front end shows the fallback filter.
- `.trolltrap-collapsed`, `.trolltrap-notice`, `.trolltrap-obfuscated`, `.trolltrap-rewritten` — inner semantic wrappers.

Key developer hooks:

- `trolltrap_register_filters` — register custom filters on the registry.
- `trolltrap_comment_filter_changed` / `trolltrap_ai_rewrite_cached` — purge page caches when a comment's moderation state or AI rewrite updates.
- `trolltrap_comment_types` — filter which `comment_type` values are evaluated automatically (defaults to `['', 'comment']`).
- `trolltrap_exempt_moderators`, `trolltrap_notice_text`, `trolltrap_collapse_summary`, `trolltrap_shadow_visible_to_viewer`, `trolltrap_ai_prompt_builder`.

```php
add_action( 'trolltrap_register_filters', function ( $registry ) {
    $registry->register( 'shout', 'Shout', function ( $text ) {
        return mb_strtoupper( $text );
    }, 1 );
} );
```

## Requirements

- WordPress 6.5 or newer (WordPress 7.0+ with Settings > Connectors for optional AI Rewrite)
- PHP 8.0 or newer

## Contributing

Issues and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) for the local dev loop and CI checks.
