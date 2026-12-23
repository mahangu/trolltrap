# Troll Trap

Troll Trap is a WordPress plugin that selectively filters and obfuscates comments based on keywords found in them — a moderation tier between `Approved` and `Unapproved` that keeps a comment visible while making its content inaccessible to readers.

> **Version: `1.0.0`** — tested across WordPress 6.5–7.2 (and nightly) on PHP 8.0–8.3. Bug reports and feedback are welcome.

Troll Trap's functionality is twofold.

## 1. Filter incoming comments automatically

The Comment Graylist under **Settings > Discussion > Troll Trap** works like WordPress' built-in Disallowed Comment Keys, checking the content, author name, URL, email, IP address and user agent of every new comment (including imports via `wp_insert_comment`). When a comment matches a keyword, the default Troll Trap filter — or a graduated severity ladder based on match count — is applied to it automatically.

![The Troll Trap and Troll Trap AI settings under Settings > Discussion](.wordpress-org/screenshot-1.png)

Each matched comment is transformed by one of eight built-in filters — pig latin, leetspeak, mocking case, uwu, reverse letters, ROT13, disemvowel (ASCII and Latin-1 accented vowels), or zalgo. Developers can register their own.

On **WordPress 7.0+**, an optional **AI Rewrite** filter uses the built-in WordPress AI Client API (`wp_ai_client_prompt()`) to rewrite individually assigned comments in any style you describe (Klingon, Shakespearean, …) using whichever provider you have configured under **Settings > Connectors** — no API keys are stored by Troll Trap.

A **Comment Allowlist** sits alongside the graylist for trusted emails, IPs, URLs, or author names. Each entry is matched **exactly** against its own author field (never the comment body or `User-Agent` header), so trusted authors bypass the graylist without exposing substring or header-spoofing bypasses.

Comments already routed to **Spam** or **Trash** (for example, spam caught by **Akismet**) are left untouched by Troll Trap so bot spam stays in Spam while Troll Trap handles human trolls.

![Trapped comments obfuscated for readers, ordinary comments left untouched](.wordpress-org/screenshot-3.png)

## 2. Filter existing comments manually

Apply the same obfuscation filters to any existing comment from the Comments panel — one comment at a time, or in bulk with the **Mark as Troll**, **Untrap**, and **Re-evaluate against graylist** bulk actions. The Comments column shows which graylist keywords each trapped comment matched and whether the AI rewrite (if used) is ready, pending, or failed.

![The Troll Trap Filter column on the Comments screen](.wordpress-org/screenshot-2.png)

Troll Trap creates a level of comment moderation between `Approved` and `Unapproved`, letting you keep a comment visible on your site while making its content inaccessible to your readers.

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

## Theming

Trapped comments get extra CSS classes on the comment wrapper so themes can style them distinctly:

- `trolltrap-trapped` — present on every trapped comment.
- `trolltrap-filter-<slug>` — the specific filter assigned (e.g. `trolltrap-filter-zalgo`).
- `trolltrap-ai-failed` — present when the AI rewrite exhausted its retries; the front end shows the fallback filter.

## Extending

Third-party plugins can register their own filters on the `trolltrap_register_filters` action:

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
