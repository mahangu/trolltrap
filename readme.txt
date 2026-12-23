=== Troll Trap ===
Contributors: mahangu
Tags: comments, comment-moderation, moderation, anti-spam, troll
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Selectively filter and obfuscate comments based on keywords — a moderation tier between Approved and Unapproved.

== Description ==

Troll Trap adds a moderation tier between "Approved" and "Unapproved": instead of forcing an all-or-nothing choice between leaving abuse untouched or deleting it outright, Troll Trap lets you collapse, shadow-hide, obfuscate, or AI-rewrite comments while preserving the original text in the database.

= Two ways to use it =

1. **Keyword graylist (automatic).** Maintain a list of keywords, emails, or IPs under Settings &gt; Discussion &gt; Troll Trap. When an incoming comment matches in its content, author name, URL, email, IP address, or user agent — even when split across HTML tags, HTML entities, zero-width characters, or combining accents — the default Troll Trap filter (or a graduated severity ladder) is applied automatically. Moderators are exempt by default, and non-comment types (such as WooCommerce order notes) are left untouched.

2. **Manual triage (per comment and bulk).** Filter directly to the **Trapped** tab on the Comments admin screen, switch any comment's filter in place via AJAX with an accessible Apply button, graylist a repeat offender's email or IP in one click with **Graylist author**, or use the **Mark as Troll**, **Untrap**, and **Re-evaluate against graylist** bulk actions.

= Built-in filters =

* **Collapse (disclosure)** — brand-safe moderation: wraps the comment in an accessible `&lt;details&gt;` disclosure toggle ("Comment collapsed by moderation — click to view") with `data-nosnippet`.
* **Shadow-hide (author only)** — hides the comment from all other readers and RSS feeds while keeping it visible to the original author (via user ID or commenter cookie) and moderators.
* **Piglatin** — converts the comment to pig latin.
* **Leetspeak** — swaps letters for numerals (l33t 5p34k).
* **Mocking Case** — aLtErNaTeS tHe CaSe of every letter.
* **uwu** — softens the text by turning r and l into w.
* **Reverse Letters** — reverses the letters of each word.
* **ROT13** — applies the ROT13 letter cipher.
* **Disemvowel** — strips ASCII and Latin-1 accented vowels (including NFD decomposed forms), leaving text that is readable, but only slowly.
* **Zalgo** — decorates the text with combining marks into "cursed" text (automatically hidden from screen readers via `aria-hidden="true"` when wrapped with a moderation notice; can be disabled in Settings).

Developers can register custom filters on the `trolltrap_register_filters` action, customize notices/summaries via filters, and hook `trolltrap_comment_filter_changed` or `trolltrap_ai_rewrite_cached` for page-cache invalidation.

= Built for accessibility, SEO, and production scale =

* **Accessibility &amp; SEO:** Trapped comments include an optional reader-facing moderation notice (always available to screen readers), mark garbled transforms `aria-hidden="true"`, and add `data-nosnippet` so obfuscated text stays out of search snippets. Allowed comment HTML (`&lt;a&gt;`, `&lt;blockquote&gt;`, `&lt;strong&gt;`, etc.) is preserved intact.
* **Excerpts &amp; RSS:** Trapped comments are also filtered in comment excerpts (Latest Comments block / widget) and RSS comment feeds (`/comments/feed/`).
* **Scale &amp; Privacy:** Clean comments leave zero rows in `wp_commentmeta` (sparse meta), dashboard stats are cached in transients with automatic invalidation, and WordPress Privacy Policy Guide and Personal Data Eraser tools are supported out of the box.

= Works alongside Akismet =

Akismet handles automated spam; Troll Trap handles human trolls. Comments routed to Spam or Trash (including spam caught by Akismet) are left alone by Troll Trap — they are not graylist-tagged, do not trigger AI rewrites, and do not inflate trapped-comment statistics. Rescuing a false positive from Spam automatically evaluates it against your graylist.

= Optional AI Rewrite (WordPress 7.0+) =

On WordPress 7.0 or newer, you can optionally enable **AI Rewrite** using the built-in WordPress AI Client API (`wp_ai_client_prompt()`). Troll Trap never stores API keys or talks directly to a specific vendor — it uses whichever provider (Anthropic, OpenAI, Google, or a custom connector) you have configured under **Settings &gt; Connectors**, and instructs the model to remove slurs, threats, harassment, and personal identifying information (PII) while rewriting in your chosen style.

== Installation ==

1. Upload the `troll-trap` folder to `/wp-content/plugins/`, or install the plugin through the Plugins screen in WordPress.
2. Activate the plugin through the Plugins screen.
3. Go to Settings &gt; Discussion and scroll to the Troll Trap section to set your Comment Graylist and Default Filter.

== Frequently Asked Questions ==

= Does Troll Trap delete comments? =

No. Troll Trap never deletes comments from your database. Depending on the filter you choose, it collapses, shadow-hides, obfuscates, or rewrites the displayed comment while preserving the original text. Clearing the filter (via the per-comment selector or the Untrap bulk action) restores the original text immediately.

= Does it send my comments anywhere? =

Not by default. All ten built-in filters run entirely on your own server. The optional AI Rewrite feature (WordPress 7.0+) is off unless you turn it on; when enabled, comments you manually assign the AI filter are sent through WordPress' built-in AI Client API to the provider you configured under Settings &gt; Connectors.

= Does it work with Akismet and WooCommerce? =

Yes. Troll Trap leaves comments flagged as spam or trash untouched so Akismet can handle bot/link spam while Troll Trap handles human trolls. By default it only evaluates standard reader comments (`comment_type` `comment` or empty), so WooCommerce order notes, pingbacks, and system action logs are never touched.

= Who can apply or clear filters? =

Only users who can moderate comments (Editors and Administrators by default). Users without `moderate_comments` see a read-only label in the Comments table.

== Screenshots ==

1. The Troll Trap and Troll Trap AI settings under Settings &gt; Discussion.
2. The Troll Trap Filter column and bulk actions on the Comments admin screen.
3. Trapped comments as they appear to site visitors, beside untouched ones.

== Changelog ==

= 1.0.0 =
* First stable release.
* Migrate optional AI Rewrite to the WordPress 7.0+ Core AI Client API (wp_ai_client_prompt() and Settings > Connectors) — provider-agnostic, with no API keys stored by Troll Trap, abuse/PII redaction instructions, and cache invalidation hooks, while keeping all ten built-in filters compatible with WordPress 6.5+.
* Add two serious, brand-safe moderation modes: **Collapse (disclosure)** (`<details>` disclosure toggle) and **Shadow-hide (author only)**, and update the default Graduated Severity ladder to Collapse -> Disemvowel -> Shadow-hide.
* Add WCAG & SEO protections: optional visible **Front-end Moderation Notice** (screen-reader-accessible when hidden visually), `aria-hidden="true"` on garbled text, `data-nosnippet`, HTML-safe text-node transforms via `wp_html_split()`, and accessible Comments column controls (`aria-label`, text `Trapped` badge, explicit Apply button via AJAX, `aria-live` status, and read-only view for non-moderators).
* Upgrade moderation triage on the Comments screen: add a **Trapped (N)** view tab linked from the Dashboard widget, eliminate nested `<form>` tags inside `#comments-form`, and add 1-click **Graylist author** (AJAX).
* Harden graylist & allowlist security: normalize HTML tag splits, HTML5 entities, zero-width/soft-hyphen characters, NFD accents, and invalid UTF-8 before graylist matching; exempt authenticated moderators by default; block anonymous spoofing of registered users' allowlisted emails; enforce exact field-specific allowlist matching without User-Agent/body matching; and prevent disabling all algorithmic filters at once.
* Scale & WordPress ecosystem polish: skip non-comment types (WooCommerce `order_note`, pingbacks, trackbacks), use sparse `wp_commentmeta` for clean comments, filter `get_comment_excerpt` and `comment_text_rss`, cache Dashboard widget stats in transients with automatic invalidation and `trolltrap_comment_filter_changed` / `trolltrap_ai_rewrite_cached` hooks, and integrate with WordPress Privacy Policy Guide and Personal Data Eraser.
* Coexist cleanly with Akismet and WordPress spam/trash queues: skip spam/trashed comments on insert, AI scheduling, stats, and CLI scans, evaluate comments rescued from Spam via `unspammed_comment`, and keep wp-admin Quick Edit/Reply AJAX unobstructed.
* Fix WordPress 6.7+ just-in-time textdomain loading notice by bootstrapping at `init` priority 5, and verify compatibility across WordPress 6.5–7.2 and PHP 8.0–8.3.

= 1.0.0-alpha.7 =
* Add wp trolltrap export-settings and import-settings (with --dry-run) so the plugin's configuration can be round-tripped between sites or saved as a backup.
* README.md and a new CONTRIBUTING.md cover the current feature set, dev workflow, and release process.

= 1.0.0-alpha.6 =
* Add a Troll Trap widget on the admin Dashboard showing how many comments are currently trapped, broken down by filter, plus an allowlisted count.
* Add CSS classes (trolltrap-trapped, trolltrap-filter-&lt;slug&gt;, trolltrap-ai-failed) on the comment wrapper so themes can style trapped comments distinctly.
* Add wp trolltrap stats for an at-a-glance filter breakdown from the command line.
* Add wp trolltrap dry-run-allowlist mirroring the existing graylist dry-run, for testing trusted-author candidates without saving them.

= 1.0.0-alpha.5 =
* Add a Comment Allowlist that lets trusted authors bypass the graylist.
* Add a Disabled Filters section so admins can hide individual transforms from the Default Filter, Severity Ladder, AI Fallback, and Mark-as-Troll choices. Already-tagged comments keep rendering.
* Invalidate the cached AI rewrite automatically when an administrator edits a comment that is on the AI filter.

= 1.0.0-alpha.4 =
* Add wp trolltrap reevaluate --all for site-wide re-evaluation against the current graylist, keyset-paginated to survive concurrent deletes.
* Let the "Send a test rewrite" panel take a custom sample sentence so admins can test their own input through the configured style.
* Add wp trolltrap dry-run-graylist for read-only previewing of which existing comments a candidate keyword list would trap.
* Extract a pure Mahangu_Troll_Trap::match_keywords() helper so the production matcher and the dry-run path share one source of truth.
* Tighten WPCS compliance on $_SERVER reads in the admin-post POST handlers.

= 1.0.0-alpha.3 =
* Add a per-comment "Regenerate AI rewrite" button in the Troll Trap Filter column so a stuck or off-style rewrite can be redone without touching anything else.
* Add a matching wp trolltrap regenerate-ai &lt;comment-id&gt; WP-CLI command.
* Retry AI rewrites automatically on transient API failures with bounded backoff.
* Surface the new "AI rewrite failed after retries" state in the Comments column and in wp trolltrap status, with a clear hint to use Regenerate.
* Harden per-comment admin-post endpoints by requiring POST.

= 1.0.0-alpha.2 =
* Preview every registered filter, applied to a sample sentence, beneath the Default Filter selector on Settings &gt; Discussion.
* Surface the matched graylist keywords (not just the count) for each trapped comment on the Comments admin screen.
* Show whether an AI rewrite is ready or pending under the filter dropdown for comments assigned the AI filter.
* Add a "Re-evaluate against graylist" bulk action on the Comments screen, so updated graylist rules can be applied retroactively.
* Add a "Settings" shortcut on the Plugins screen that jumps to the Troll Trap section under Settings &gt; Discussion.
* Add WP-CLI commands: wp trolltrap mark, untrap, reevaluate, status, filters.
* Fix the author name spelling in the plugin header.
* Expand CI coverage with end-to-end tests for the comment_text rendering pipeline, the admin column HTML, the plugin action link, the re-evaluate bulk action, and the WP-CLI class.

= 1.0.0-alpha.1 =
* First public alpha.
* Keyword graylist that automatically applies a filter to matching comments.
* Per-comment filter selection on the Comments admin screen.
* Mark as Troll and Untrap bulk actions.
* Eight built-in filters: Piglatin, Leetspeak, Mocking Case, uwu, Reverse Letters, ROT13, Disemvowel and Zalgo — each multibyte- and whitespace-safe.
* A filter registry with a trolltrap_register_filters action for registering custom filters.
* Optional graduated severity: escalate the filter by how many graylist keywords a comment matches.
* Optional AI Rewrite filter.
