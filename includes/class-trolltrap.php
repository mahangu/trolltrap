<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require 'class-trolltrap-filters.php';
require 'class-trolltrap-convert.php';
require 'class-trolltrap-ai.php';
require 'class-trolltrap-settings.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require 'class-trolltrap-cli.php';
	WP_CLI::add_command( 'trolltrap', 'Mahangu_Troll_Trap_CLI' );
}


class Mahangu_Troll_Trap {


	private static $instance = null;

	public $settings;

	public $convert;

	/**
	 * The filter registry.
	 *
	 * @var Mahangu_Troll_Trap_Filters
	 */
	public $filters;

	/**
	 * The optional AI rewriting feature.
	 *
	 * @var Mahangu_Troll_Trap_AI
	 */
	public $ai;


	public function __construct() {

		// Tag new comments against the graylist. We hook wp_insert_comment
		// rather than comment_post because wp_insert_comment is the single
		// insertion choke point: comment_post only fires from the
		// wp_new_comment() path, so comments created directly by import/migration
		// plugins via wp_insert_comment() would otherwise slip through untagged.
		add_action( 'wp_insert_comment', array( $this, 'comments_tag' ), 10, 1 );

		// When an admin rescues a comment from Spam (e.g. an Akismet false
		// positive that was skipped on insert), evaluate it if still untagged.
		add_action( 'unspammed_comment', array( $this, 'maybe_tag_on_unspam' ), 10, 1 );

		// Keep cached dashboard/view stats in sync when comment statuses change.
		add_action( 'transition_comment_status', array( $this, 'invalidate_stats_cache' ) );
		add_action( 'deleted_comment', array( $this, 'invalidate_stats_cache' ) );

		// Hide shadow-hidden comments from non-author visitors across both
		// WP_Comment_Query (Comments block, Latest Comments, REST, feeds) and
		// classic theme comments_template() loops.
		add_filter( 'the_comments', array( $this, 'filter_shadow_comments' ), 10, 2 );
		add_filter( 'comments_array', array( $this, 'filter_shadow_comments' ), 10, 2 );

		// Transform the comment text before WordPress' own formatting filters
		// run (make_clickable at 9, wpautop at 30, ...). Text-node splitting
		// preserves any allowed HTML tags already present in the comment while
		// still obfuscating plain-text URLs ahead of make_clickable.
		add_filter( 'comment_text', array( $this, 'comments_render' ), 8, 2 );

		// Also obfuscate comment excerpts used by the Latest Comments block
		// and Recent Comments widget so trapped text does not leak there.
		add_filter( 'get_comment_excerpt', array( $this, 'comments_render_excerpt' ), 10, 3 );

		// Ensure comments in RSS feeds (/comments/feed/) respect Troll Trap too.
		add_filter( 'comment_text_rss', array( $this, 'comments_render_rss' ), 8, 1 );

		// Surface the trapped state in the comment's CSS class list so themes
		// can style trapped comments distinctly (greyed out, italic, etc.).
		add_filter( 'comment_class', array( $this, 'comment_css_classes' ), 10, 3 );

		// WordPress Privacy Policy guidance & Personal Data Eraser support.
		add_action( 'admin_init', array( $this, 'register_privacy_policy' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_privacy_eraser' ) );
	}


	public static function instance() {

		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
			self::$instance->initialize_global_objects();
		}

		return self::$instance;
	}


	public function initialize_global_objects() {

		$this->convert = new Mahangu_Troll_Trap_Convert(); // Text manipulation class.

		$this->filters = new Mahangu_Troll_Trap_Filters(); // Filter registry.
		$this->register_default_filters();

		$this->ai = new Mahangu_Troll_Trap_AI( $this->filters ); // Optional AI rewriting via WP AI Client.

		/**
		 * Fires after the built-in filters are registered, so third-party code
		 * can add its own.
		 *
		 * @since 1.0.0
		 * @param Mahangu_Troll_Trap_Filters $filters The filter registry.
		 */
		do_action( 'trolltrap_register_filters', $this->filters );

		$this->settings = new Mahangu_Troll_Trap_Settings( $this->filters ); // Settings + Comments panel.
	}


	/**
	 * Register the filters that ship with the plugin.
	 */
	private function register_default_filters() {

		$this->filters->register( 'collapse', __( 'Collapse (disclosure)', 'troll-trap' ), array( $this->convert, 'collapse' ), 2, true );
		$this->filters->register( 'shadow', __( 'Shadow-hide (author only)', 'troll-trap' ), array( $this->convert, 'shadow' ), 3, true );
		$this->filters->register( 'piglatin', __( 'Piglatin', 'troll-trap' ), array( $this->convert, 'pig_latin' ), 1 );
		$this->filters->register( 'leetspeak', __( 'Leetspeak', 'troll-trap' ), array( $this->convert, 'leetspeak' ), 1 );
		$this->filters->register( 'mocking', __( 'Mocking Case', 'troll-trap' ), array( $this->convert, 'mocking' ), 1 );
		$this->filters->register( 'uwu', __( 'uwu', 'troll-trap' ), array( $this->convert, 'uwu' ), 1 );
		$this->filters->register( 'reverse', __( 'Reverse Letters', 'troll-trap' ), array( $this->convert, 'reverse' ), 2 );
		$this->filters->register( 'rot13', __( 'ROT13', 'troll-trap' ), array( $this->convert, 'rot13' ), 2 );
		$this->filters->register( 'disemvowel', __( 'Disemvowel', 'troll-trap' ), array( $this->convert, 'disemvowel' ), 3 );
		$this->filters->register( 'zalgo', __( 'Zalgo', 'troll-trap' ), array( $this->convert, 'zalgo' ), 3 );
		$this->filters->register( 'none', __( 'None', 'troll-trap' ), null, 0, true );
	}


	/**
	 * The default graduated-severity ladder: keyword-match count to filter slug.
	 *
	 * @return array<int,string>
	 */
	public static function default_severity_ladder() {

		return array(
			1 => 'collapse',
			2 => 'disemvowel',
			3 => 'shadow',
		);
	}


	/**
	 * Comment types eligible for automatic Troll Trap evaluation.
	 *
	 * Defaults to standard reader comments only ('comment' and legacy empty
	 * string), so WooCommerce order notes, action logs, pingbacks, and
	 * trackbacks are never touched or bloated with commentmeta rows.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function allowed_comment_types() {

		/**
		 * Filter the list of comment_type values Troll Trap evaluates automatically.
		 *
		 * @since 1.0.0
		 * @param string[] $types Allowed comment_type values.
		 */
		return (array) apply_filters( 'trolltrap_comment_types', array( '', 'comment' ) );
	}


	/**
	 * Whether a comment is in a spam or trash status that Troll Trap should
	 * leave untouched (e.g. spam already caught by Akismet or core moderation).
	 *
	 * @since 1.0.0
	 * @param WP_Comment $comment Comment object.
	 * @return bool
	 */
	public static function is_ignored_comment_status( $comment ) {

		if ( ! $comment || ! isset( $comment->comment_approved ) ) {
			return false;
		}

		return in_array( (string) $comment->comment_approved, array( 'spam', 'trash', 'post-trashed' ), true );
	}


	/**
	 * Invalidate cached dashboard/view stats whenever trapped state changes.
	 */
	public function invalidate_stats_cache() {
		delete_transient( 'trolltrap_dashboard_stats' );
	}


	/**
	 * Notify caches and third-party page-cache plugins whenever a comment's
	 * Troll Trap filter changes so front-end output updates promptly.
	 *
	 * @since 1.0.0
	 * @param int    $comment_id Comment ID.
	 * @param string $filter     Assigned filter slug ('none' or '' when untrapped).
	 */
	public static function notify_filter_changed( $comment_id, $filter ) {

		$comment_id = absint( $comment_id );
		delete_transient( 'trolltrap_dashboard_stats' );

		if ( ! $comment_id ) {
			return;
		}

		clean_comment_cache( $comment_id );

		$comment = get_comment( $comment_id );
		if ( $comment && ! empty( $comment->comment_post_ID ) ) {
			clean_post_cache( (int) $comment->comment_post_ID );
		}

		/**
		 * Fires after a comment's Troll Trap filter changes.
		 *
		 * Page-cache plugins or custom integrations can hook here to purge the
		 * post URL or react to moderation changes.
		 *
		 * @since 1.0.0
		 * @param int    $comment_id Comment ID.
		 * @param string $filter     The assigned filter slug (or 'none' / '').
		 */
		do_action( 'trolltrap_comment_filter_changed', $comment_id, (string) $filter );
	}


	/**
	 * Evaluate a comment rescued from Spam if it has not been tagged yet.
	 *
	 * @since 1.0.0
	 * @param int $comment_id Comment ID.
	 */
	public function maybe_tag_on_unspam( $comment_id ) {

		$comment_id = absint( $comment_id );

		if ( ! $comment_id ) {
			return;
		}

		if ( '' === (string) get_comment_meta( $comment_id, '_trolltrap_filter', true ) ) {
			$this->comments_tag( $comment_id );
		}
	}


	/**
	 * Tag a newly inserted comment if it matches the Comment Graylist.
	 *
	 * Hooks into 'wp_insert_comment' and skips non-comment types (e.g.
	 * WooCommerce order notes, pingbacks) as well as comments already marked
	 * as spam or trash (such as spam caught by Akismet via pre_comment_approved).
	 * Uses sparse commentmeta: clean comments with zero matches leave zero
	 * rows in wp_commentmeta.
	 *
	 * @since 0.1.0
	 * @param int $comment_id The ID of the newly inserted comment.
	 */
	public function comments_tag( $comment_id ) {

		$comment = get_comment( $comment_id );

		if ( ! $comment ) {
			return;
		}

		// Only evaluate standard comments (skip WooCommerce order_note,
		// pingback, trackback, action_log, etc.).
		$comment_type = isset( $comment->comment_type ) ? (string) $comment->comment_type : '';
		if ( ! in_array( $comment_type, self::allowed_comment_types(), true ) ) {
			return;
		}

		// Coexist cleanly with Akismet and WordPress spam/trash queues:
		// do not tag or trap comments already routed to spam or trash.
		if ( self::is_ignored_comment_status( $comment ) ) {
			return;
		}

		// Exempt authenticated moderators (e.g. Editors and Administrators) so
		// replying to a troll and quoting a graylisted word never traps the
		// moderator's own reply.
		$user_id = isset( $comment->user_id ) ? (int) $comment->user_id : 0;
		if ( $user_id > 0 && user_can( $user_id, 'moderate_comments' ) ) {
			/**
			 * Filter whether authenticated moderators bypass automatic graylist trapping.
			 *
			 * @since 1.0.0
			 * @param bool       $exempt  True to exempt moderators by default.
			 * @param WP_Comment $comment Comment being evaluated.
			 */
			if ( apply_filters( 'trolltrap_exempt_moderators', true, $comment ) ) {
				delete_comment_meta( $comment_id, '_trolltrap_filter' );
				delete_comment_meta( $comment_id, '_trolltrap_match_count' );
				delete_comment_meta( $comment_id, '_trolltrap_matched_keywords' );
				delete_comment_meta( $comment_id, '_trolltrap_allowed' );
				self::notify_filter_changed( $comment_id, 'none' );
				return;
			}
		}

		// An allowlist match short-circuits graylist matching: trusted
		// commenters can mention a graylisted keyword without being trapped.
		// Uses exact, field-specific matching (email, IP, URL, or author name)
		// and excludes both comment_content and comment_agent (User-Agent).
		$allow_hit = self::match_allowlist(
			$comment,
			self::allowed_from_option()
		);

		if ( ! empty( $allow_hit ) ) {
			update_comment_meta( $comment_id, '_trolltrap_filter', 'none' );
			delete_comment_meta( $comment_id, '_trolltrap_match_count' );
			delete_comment_meta( $comment_id, '_trolltrap_matched_keywords' );
			update_comment_meta( $comment_id, '_trolltrap_allowed', $allow_hit );
			self::notify_filter_changed( $comment_id, 'none' );
			return;
		}

		delete_comment_meta( $comment_id, '_trolltrap_allowed' );

		$matched     = self::match_keywords( $comment, self::words_from_option() );
		$match_count = count( $matched );

		// Sparse meta: clean comments with zero matches leave zero rows in
		// wp_commentmeta (and re-evaluating a previously trapped comment clears
		// its stale meta cleanly).
		if ( 0 === $match_count ) {
			delete_comment_meta( $comment_id, '_trolltrap_filter' );
			delete_comment_meta( $comment_id, '_trolltrap_match_count' );
			delete_comment_meta( $comment_id, '_trolltrap_matched_keywords' );
			self::notify_filter_changed( $comment_id, 'none' );
			return;
		}

		$resolved = $this->resolve_filter( $match_count );

		update_comment_meta( $comment_id, '_trolltrap_filter', $resolved );
		update_comment_meta( $comment_id, '_trolltrap_match_count', $match_count );
		update_comment_meta( $comment_id, '_trolltrap_matched_keywords', $matched );
		self::notify_filter_changed( $comment_id, $resolved );
	}


	/**
	 * Pure matcher: return the keywords from $words that the given comment
	 * matches, in the order they were supplied. No writes, no side effects.
	 * Mirrors WordPress' own wp_check_comment_disallowed_list() shape.
	 *
	 * Centralised so the production comments_tag path and the read-only CLI
	 * dry-run share one source of truth.
	 *
	 * @since 1.0.0
	 * @param WP_Comment $comment Comment to test.
	 * @param string[]   $words   Candidate keywords (already trimmed of empty entries).
	 * @return string[] The subset of $words that matched the comment.
	 */
	public static function match_keywords( $comment, $words ) {

		return self::match_keywords_in(
			$comment,
			$words,
			array( 'comment_author', 'comment_author_email', 'comment_author_url', 'comment_content', 'comment_author_IP', 'comment_agent' )
		);
	}


	/**
	 * Scrub invalid UTF-8 bytes so PCRE UTF-8 patterns never fail silently on
	 * malformed input (PREG_BAD_UTF8_ERROR).
	 *
	 * @param string $text Raw string.
	 * @return string Valid UTF-8 string.
	 */
	private static function scrub_utf8( $text ) {

		$text = (string) $text;

		if ( function_exists( 'mb_scrub' ) ) {
			return mb_scrub( $text, 'UTF-8' );
		}

		return wp_check_invalid_utf8( $text, true );
	}


	/**
	 * Normalize text for graylist matching so simple obfuscation tricks cannot
	 * evade keywords: scrubs invalid UTF-8, strips HTML tags (e.g. b<b>a</b>dger),
	 * decodes HTML5 entities (e.g. b&#97;dger), removes invisible zero-width and
	 * soft-hyphen characters, and normalizes Unicode to NFC when intl is present.
	 *
	 * @since 1.0.0
	 * @param string $text Raw field or keyword value.
	 * @return string Normalized plain-text UTF-8 string.
	 */
	public static function normalize_for_match( $text ) {

		$clean = self::scrub_utf8( $text );

		// Strip HTML tags without inserting extra whitespace so split words
		// like "b<b>a</b>dger" collapse back into "badger".
		$clean = wp_strip_all_tags( $clean, false );

		// Decode named and numeric HTML5 entities (e.g. "b&#97;dger" -> "badger").
		$clean = html_entity_decode( $clean, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean = self::scrub_utf8( $clean );

		// Remove invisible formatting characters (zero-width space/joiners,
		// BOM, soft hyphen, word joiner) commonly injected inside words.
		$stripped = preg_replace( '/[\x{200B}-\x{200D}\x{FEFF}\x{00AD}\x{2060}]/u', '', $clean );
		if ( is_string( $stripped ) ) {
			$clean = $stripped;
		}

		// Canonicalize combining accents (NFD -> NFC) so decomposed forms
		// match precomposed keywords consistently.
		if ( class_exists( 'Normalizer' ) ) {
			$nfc = Normalizer::normalize( $clean, Normalizer::FORM_C );
			if ( is_string( $nfc ) ) {
				$clean = $nfc;
			}
		}

		return $clean;
	}


	/**
	 * Like match_keywords, but restricted to a chosen subset of comment fields.
	 * Used by the graylist matcher for substring matching across fields.
	 *
	 * @since 1.0.0
	 * @param WP_Comment $comment Comment to test.
	 * @param string[]   $words   Candidate keywords.
	 * @param string[]   $fields  Comment property names to test against.
	 * @return string[] The subset of $words that matched any of the listed fields.
	 */
	public static function match_keywords_in( $comment, $words, $fields ) {

		$matched = array();

		// Precompute scrubbed raw and normalized plain-text views once per field.
		$raw_fields        = array();
		$normalized_fields = array();

		foreach ( (array) $fields as $field ) {
			if ( ! isset( $comment->$field ) ) {
				continue;
			}
			$raw                         = self::scrub_utf8( (string) $comment->$field );
			$raw_fields[ $field ]        = $raw;
			$normalized_fields[ $field ] = self::normalize_for_match( $raw );
		}

		foreach ( (array) $words as $word ) {
			$word = trim( (string) $word );

			if ( '' === $word ) {
				continue;
			}

			$raw_word        = self::scrub_utf8( $word );
			$normalized_word = trim( self::normalize_for_match( $word ) );

			// Escape so a '#' in the keyword cannot break the pattern delimiter.
			// The 'i' flag is case-insensitive and the 'u' flag enables UTF-8
			// Unicode case-folding across accented characters.
			$raw_pattern  = '' !== $raw_word ? '#' . preg_quote( $raw_word, '#' ) . '#iu' : '';
			$norm_pattern = '' !== $normalized_word ? '#' . preg_quote( $normalized_word, '#' ) . '#iu' : '';

			foreach ( $raw_fields as $field => $raw_val ) {
				$hit_raw  = '' !== $raw_pattern && 1 === preg_match( $raw_pattern, $raw_val );
				$hit_norm = '' !== $norm_pattern && 1 === preg_match( $norm_pattern, $normalized_fields[ $field ] );

				if ( $hit_raw || $hit_norm ) {
					$matched[] = $word;
					break;
				}
			}
		}

		return $matched;
	}


	/**
	 * Pure allowlist matcher: match each candidate entry exactly against the
	 * single author identity field it corresponds to (email, IP, URL, or
	 * author name).
	 *
	 * Deliberately avoids substring matching and excludes both comment_content
	 * and comment_agent (User-Agent), so a commenter cannot bypass the graylist
	 * by embedding a trusted token in their User-Agent header, body, or a
	 * spoofed substring. If an allowlisted email belongs to a registered
	 * WordPress user, the comment must also be authenticated as that user.
	 *
	 * @since 1.0.0
	 * @param WP_Comment $comment Comment to test.
	 * @param string[]   $entries Candidate allowlist entries.
	 * @return string[] The subset of $entries that matched the comment.
	 */
	public static function match_allowlist( $comment, $entries ) {

		$matched = array();

		$author_email = isset( $comment->comment_author_email ) ? trim( (string) $comment->comment_author_email ) : '';
		$author_ip    = isset( $comment->comment_author_IP ) ? trim( (string) $comment->comment_author_IP ) : '';
		$author_url   = isset( $comment->comment_author_url ) ? rtrim( trim( (string) $comment->comment_author_url ), '/' ) : '';
		$author_name  = isset( $comment->comment_author ) ? trim( (string) $comment->comment_author ) : '';
		$comment_uid  = isset( $comment->user_id ) ? (int) $comment->user_id : 0;

		foreach ( (array) $entries as $entry ) {
			$entry = trim( (string) $entry );

			if ( '' === $entry ) {
				continue;
			}

			// 1. Email address: exact case-insensitive match against comment_author_email only.
			// If this email belongs to a registered WP user, require the comment
			// to be posted while authenticated as that user so anonymous trolls
			// cannot spoof a registered user's email to bypass the graylist.
			if ( false !== strpos( $entry, '@' ) ) {
				if ( '' !== $author_email && 0 === strcasecmp( $author_email, $entry ) ) {
					$registered_user = get_user_by( 'email', $entry );
					if ( $registered_user instanceof WP_User && (int) $registered_user->ID !== $comment_uid ) {
						continue;
					}
					$matched[] = $entry;
				}
				continue;
			}

			// 2. IP address (IPv4 or IPv6): exact match against comment_author_IP only.
			if ( false !== filter_var( $entry, FILTER_VALIDATE_IP ) ) {
				if ( '' !== $author_ip && self::ips_match( $author_ip, $entry ) ) {
					$matched[] = $entry;
				}
				continue;
			}

			// 3. URL: exact case-insensitive match (ignoring trailing slash) against comment_author_url only.
			if ( 0 === stripos( $entry, 'http://' ) || 0 === stripos( $entry, 'https://' ) ) {
				$normalized_entry = rtrim( $entry, '/' );
				if ( '' !== $author_url && 0 === strcasecmp( $author_url, $normalized_entry ) ) {
					$matched[] = $entry;
				}
				continue;
			}

			// 4. Author display name: exact case-insensitive match against comment_author only.
			if ( '' !== $author_name && 0 === strcasecmp( $author_name, $entry ) ) {
				$matched[] = $entry;
			}
		}

		return $matched;
	}


	/**
	 * Compare two IP addresses for exact equality, normalizing IPv6 forms via
	 * inet_pton() when both are valid IPs.
	 *
	 * @param string $left  First IP address.
	 * @param string $right Second IP address.
	 * @return bool
	 */
	private static function ips_match( $left, $right ) {

		if ( $left === $right ) {
			return true;
		}

		if ( function_exists( 'inet_pton' ) ) {
			$left_bin  = @inet_pton( $left ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid IP strings simply return false.
			$right_bin = @inet_pton( $right ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid IP strings simply return false.

			if ( false !== $left_bin && false !== $right_bin ) {
				return $left_bin === $right_bin;
			}
		}

		return false;
	}


	/**
	 * Comment fields the allowlist may match against. Deliberately excludes
	 * comment_content and comment_agent (User-Agent).
	 *
	 * @return string[]
	 */
	public static function allowlist_match_fields() {

		return array( 'comment_author', 'comment_author_email', 'comment_author_url', 'comment_author_IP' );
	}


	/**
	 * Parse the stored graylist option into a clean array of keywords, dropping
	 * empty lines and surrounding whitespace.
	 *
	 * @return string[]
	 */
	public static function words_from_option() {

		return self::lines_from_option( 'trolltrap_words' );
	}


	/**
	 * Parse the stored allowlist option (one email/IP/URL/name per line) into a
	 * clean array, dropping empty lines and whitespace.
	 *
	 * @return string[]
	 */
	public static function allowed_from_option() {

		return self::lines_from_option( 'trolltrap_allowed' );
	}


	/**
	 * Generic helper to read a newline-separated option as a clean string array.
	 *
	 * @param string $option_name Option key.
	 * @return string[]
	 */
	private static function lines_from_option( $option_name ) {

		$raw = (string) get_option( $option_name, '' );

		return array_values(
			array_filter(
				array_map( 'trim', preg_split( '/\r\n|\r|\n/', $raw ) ),
				static function ( $w ) {
					return '' !== $w;
				}
			)
		);
	}


	/**
	 * Decide which filter a comment receives, given how many distinct graylist
	 * keywords it matched.
	 *
	 * Only synchronous algorithmic filters are eligible for automatic graylist
	 * assignment so an import or graylist wave cannot trigger mass billable AI
	 * rewrites.
	 *
	 * With graduated severity disabled, any match applies the single default
	 * filter. With it enabled, the configured ladder maps the match count to a
	 * filter (the third rung covers "3 or more").
	 *
	 * @since 1.0.0
	 * @param int $match_count Number of graylist keywords the comment matched.
	 * @return string The filter slug to apply.
	 */
	private function resolve_filter( $match_count ) {

		if ( $match_count < 1 ) {
			return 'none';
		}

		$algorithmic = array_keys( $this->filters->algorithmic() );

		if ( '1' === (string) get_option( 'trolltrap_graduated_enabled', '0' ) ) {

			$ladder = get_option( 'trolltrap_severity_ladder', self::default_severity_ladder() );
			$rung   = min( $match_count, 3 );

			if ( is_array( $ladder ) && isset( $ladder[ $rung ] ) && in_array( $ladder[ $rung ], $algorithmic, true ) ) {
				return $ladder[ $rung ];
			}
		}

		$default = (string) get_option( 'trolltrap_default_filter', 'piglatin' );

		return in_array( $default, $algorithmic, true ) ? $default : 'piglatin';
	}


	/**
	 * Append trolltrap-* CSS classes to a comment's wrapper when it has a
	 * non-trivial Troll Trap filter. Lets theme authors target trapped
	 * comments without re-implementing the meta read.
	 *
	 * Class shape:
	 *   - trolltrap-trapped               (always, when filter is not 'none')
	 *   - trolltrap-filter-<slug>         (the assigned filter slug, sanitized)
	 *   - trolltrap-ai-failed             (when filter is 'llm' and retries are exhausted)
	 *
	 * @param string[] $classes     The comment's classes.
	 * @param string[] $css_classes Additional classes passed to comment_class (unused).
	 * @param int      $comment_id  Comment ID.
	 * @return string[]
	 */
	public function comment_css_classes( $classes, $css_classes, $comment_id ) {

		unset( $css_classes );

		$slug = (string) get_comment_meta( $comment_id, '_trolltrap_filter', true );

		if ( '' === $slug || 'none' === $slug ) {
			return $classes;
		}

		$classes[] = 'trolltrap-trapped';
		$classes[] = 'trolltrap-filter-' . sanitize_html_class( $slug );

		if ( 'llm' === $slug && $this->ai && $this->ai->has_failed( $comment_id ) ) {
			$classes[] = 'trolltrap-ai-failed';
		}

		return $classes;
	}

	/**
	 * Whether the current request is rendering comments inside wp-admin
	 * (including Core's wp-admin comment moderation AJAX endpoints such as
	 * Quick Edit and Admin Reply), where moderators need to see raw text.
	 *
	 * Front-end AJAX handlers (load-more, infinite scroll) still receive
	 * obfuscated text.
	 *
	 * @return bool
	 */
	private function is_admin_context() {

		if ( ! is_admin() ) {
			return false;
		}

		if ( ! wp_doing_ajax() ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of the AJAX action name to avoid obfuscating wp-admin Quick Edit / Reply responses.
		$action        = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		$admin_actions = array( 'edit-comment', 'replyto-comment', 'get-comments', 'dim-comment', 'delete-comment' );

		return in_array( $action, $admin_actions, true );
	}

	/**
	 * Apply a synchronous filter only to text nodes so any allowed HTML tags
	 * inside a comment (<a>, <blockquote>, <strong>, <code>, ...) stay valid
	 * and cannot break the surrounding page layout.
	 *
	 * @param string $slug    Filter slug.
	 * @param string $content Raw or HTML comment string.
	 * @return string
	 */
	public function apply_html_safe( $slug, $content ) {

		$content = (string) $content;

		if ( '' === $slug || 'none' === $slug || '' === $content ) {
			return $content;
		}

		if ( false === strpos( $content, '<' ) || ! function_exists( 'wp_html_split' ) ) {
			return $this->filters->apply( $slug, $content );
		}

		$chunks = wp_html_split( $content );

		foreach ( $chunks as $i => $chunk ) {
			if ( '' === $chunk || '<' === $chunk[0] ) {
				continue;
			}
			$chunks[ $i ] = $this->filters->apply( $slug, $chunk );
		}

		return implode( '', $chunks );
	}

	/**
	 * Whether a shadow-hidden comment should be visible to the current viewer.
	 *
	 * Visible to:
	 *   1. Moderators (users with moderate_comments)
	 *   2. The authenticated user who posted the comment
	 *   3. A guest commenter whose WordPress commenter cookie matches the
	 *      comment's author email (or author name + IP when email is empty)
	 *
	 * Hidden from every other visitor so trolls think their comment posted
	 * normally while readers never see it.
	 *
	 * @since 1.0.0
	 * @param WP_Comment $comment Comment object.
	 * @return bool
	 */
	public function is_shadow_comment_visible_to_viewer( $comment ) {

		if ( ! $comment instanceof WP_Comment ) {
			return false;
		}

		$visible = false;

		if ( current_user_can( 'moderate_comments' ) ) {
			$visible = true;
		} else {
			$current_uid = get_current_user_id();
			$comment_uid = isset( $comment->user_id ) ? (int) $comment->user_id : 0;

			if ( $current_uid > 0 && $comment_uid === $current_uid ) {
				$visible = true;
			} elseif ( function_exists( 'wp_get_current_commenter' ) ) {
				$commenter     = wp_get_current_commenter();
				$cookie_email  = isset( $commenter['comment_author_email'] ) ? trim( (string) $commenter['comment_author_email'] ) : '';
				$cookie_author = isset( $commenter['comment_author'] ) ? trim( (string) $commenter['comment_author'] ) : '';
				$comment_email = isset( $comment->comment_author_email ) ? trim( (string) $comment->comment_author_email ) : '';
				$comment_name  = isset( $comment->comment_author ) ? trim( (string) $comment->comment_author ) : '';

				if ( '' !== $cookie_email && '' !== $comment_email && 0 === strcasecmp( $cookie_email, $comment_email ) ) {
					$visible = true;
				} elseif ( '' === $comment_email && '' !== $cookie_author && 0 === strcasecmp( $cookie_author, $comment_name ) ) {
					$remote_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
					$author_ip = isset( $comment->comment_author_IP ) ? trim( (string) $comment->comment_author_IP ) : '';
					if ( '' !== $remote_ip && '' !== $author_ip && self::ips_match( $remote_ip, $author_ip ) ) {
						$visible = true;
					}
				}
			}
		}

		/**
		 * Filter whether a shadow-hidden comment is visible to the current viewer.
		 *
		 * @since 1.0.0
		 * @param bool       $visible Whether the viewer can see the comment.
		 * @param WP_Comment $comment The shadow-hidden comment.
		 */
		return (bool) apply_filters( 'trolltrap_shadow_visible_to_viewer', $visible, $comment );
	}

	/**
	 * Remove shadow-hidden comments from front-end comment lists for every
	 * visitor except the original author and moderators.
	 *
	 * Hooks into both 'the_comments' (WP_Comment_Query, Comments block, Latest
	 * Comments, REST, feeds) and 'comments_array' (classic comments_template).
	 *
	 * @since 1.0.0
	 * @param array $comments Array of WP_Comment objects (or IDs/counts).
	 * @param mixed $context  Query object or post ID (unused).
	 * @return array
	 */
	public function filter_shadow_comments( $comments, $context = null ) {

		unset( $context );

		if ( $this->is_admin_context() || ! is_array( $comments ) || empty( $comments ) ) {
			return $comments;
		}

		$filtered = array();

		foreach ( $comments as $comment ) {
			if ( ! $comment instanceof WP_Comment ) {
				$filtered[] = $comment;
				continue;
			}

			$slug = (string) get_comment_meta( $comment->comment_ID, '_trolltrap_filter', true );

			if ( 'shadow' === $slug && ! $this->is_shadow_comment_visible_to_viewer( $comment ) ) {
				continue;
			}

			$filtered[] = $comment;
		}

		return $filtered;
	}

	/**
	 * Wrap transformed comment output with WCAG-accessible moderation notice
	 * and SEO data-nosnippet protection.
	 *
	 * For garbled algorithmic transforms (Zalgo, Disemvowel, Reverse Letters,
	 * etc.), marks the obfuscated text aria-hidden="true" so screen readers
	 * announce the clear moderation notice instead of choking on combining
	 * marks or letter soup.
	 *
	 * @param string $transformed The transformed or AI-rewritten comment text.
	 * @param string $slug        Applied filter slug.
	 * @param bool   $is_ai       True when serving a cached AI rewrite.
	 * @return string
	 */
	private function wrap_transformed_output( $transformed, $slug, $is_ai = false ) {

		$show_notice = ( '1' === (string) get_option( 'trolltrap_show_notice', '1' ) );

		if ( $is_ai ) {
			$default_notice = __( 'This comment was rewritten by moderation.', 'troll-trap' );
		} else {
			$default_notice = __( 'This comment was obscured by moderation.', 'troll-trap' );
		}

		/**
		 * Filter the reader-facing moderation notice shown on trapped comments.
		 *
		 * @since 1.0.0
		 * @param string $notice Default notice text.
		 * @param string $slug   Filter slug.
		 * @param bool   $is_ai  Whether this is an AI rewrite.
		 */
		$notice = (string) apply_filters( 'trolltrap_notice_text', $default_notice, $slug, $is_ai );

		$notice_class = $show_notice ? 'trolltrap-notice' : 'trolltrap-notice screen-reader-text';
		$notice_html  = sprintf(
			'<p class="%1$s" data-nosnippet><em>%2$s</em></p>',
			esc_attr( $notice_class ),
			esc_html( $notice )
		);

		if ( $is_ai ) {
			return $notice_html . "\n" . '<div class="trolltrap-rewritten" data-nosnippet>' . $transformed . '</div>';
		}

		return $notice_html . "\n" . '<div class="trolltrap-obfuscated" aria-hidden="true" data-nosnippet>' . $transformed . '</div>';
	}

	/**
	 * Filter a comment's displayed text according to its stored filter.
	 *
	 * Hooks into 'comment_text' at priority 8, ahead of WordPress' own
	 * formatting filters, so transforms operate on raw text nodes while
	 * keeping allowed comment HTML tags intact.
	 *
	 * @since 0.1.0
	 * @param string          $content The comment text.
	 * @param WP_Comment|null $comment The comment object, when supplied by the caller.
	 * @return string
	 */
	public function comments_render( $content, $comment = null ) {

		if ( $this->is_admin_context() ) {
			return $content;
		}

		// The Comments block and the REST API pass the comment as an argument
		// but do not set the global $comment that get_comment_ID() relies on,
		// so prefer the passed object and only fall back to the global.
		$comment_obj = $comment instanceof WP_Comment ? $comment : get_comment( get_comment_ID() );
		$comment_id  = $comment_obj instanceof WP_Comment ? (int) $comment_obj->comment_ID : (int) get_comment_ID();

		$comment_filter = $comment_id ? (string) get_comment_meta( $comment_id, '_trolltrap_filter', true ) : '';

		if ( '' === $comment_filter || 'none' === $comment_filter ) {
			return $content;
		}

		// Collapse mode: accessible <details> disclosure with data-nosnippet.
		if ( 'collapse' === $comment_filter ) {
			/**
			 * Filter the summary text on a collapsed comment's <details> disclosure.
			 *
			 * @since 1.0.0
			 * @param string $summary Default summary text.
			 * @param int    $comment_id Comment ID.
			 */
			$summary = (string) apply_filters(
				'trolltrap_collapse_summary',
				__( 'Comment collapsed by moderation — click to view', 'troll-trap' ),
				$comment_id
			);

			return sprintf(
				'<details class="trolltrap-collapsed" data-nosnippet><summary>%1$s</summary><div class="trolltrap-collapsed-content">%2$s</div></details>',
				esc_html( $summary ),
				$content
			);
		}

		// Shadow-hide mode: hidden from non-author visitors; normal for the author;
		// moderators viewing the front end see a clear indicator.
		if ( 'shadow' === $comment_filter ) {
			if ( ! $comment_obj instanceof WP_Comment || ! $this->is_shadow_comment_visible_to_viewer( $comment_obj ) ) {
				return '';
			}

			$current_uid = get_current_user_id();
			$is_author   = ( $current_uid > 0 && $current_uid === (int) $comment_obj->user_id );
			if ( current_user_can( 'moderate_comments' ) && ! $is_author ) {
				$note = sprintf(
					'<p class="trolltrap-notice trolltrap-shadow-notice" data-nosnippet><em>%s</em></p>',
					esc_html__( 'Shadow-hidden — visible only to the comment author and moderators.', 'troll-trap' )
				);
				return $note . "\n" . $content;
			}

			return $content;
		}

		// The AI filter serves a cached rewrite with transparent attribution;
		// while pending or failed it falls back to an algorithmic filter.
		if ( 'llm' === $comment_filter ) {
			$rewritten = $this->ai->cached_text( $comment_id );
			if ( null !== $rewritten ) {
				return $this->wrap_transformed_output( $rewritten, 'llm', true );
			}
			$fallback = $this->ai->fallback_slug();
			if ( 'collapse' === $fallback ) {
				return $this->comments_render_fallback_collapse( $content, $comment_id );
			}
			if ( 'shadow' === $fallback ) {
				return ( $comment_obj instanceof WP_Comment && $this->is_shadow_comment_visible_to_viewer( $comment_obj ) ) ? $content : '';
			}
			return $this->wrap_transformed_output( $this->apply_html_safe( $fallback, $content ), $fallback, false );
		}

		return $this->wrap_transformed_output( $this->apply_html_safe( $comment_filter, $content ), $comment_filter, false );
	}

	/**
	 * Render the Collapse disclosure when used as an AI fallback.
	 *
	 * @param string $content    Comment content.
	 * @param int    $comment_id Comment ID.
	 * @return string
	 */
	private function comments_render_fallback_collapse( $content, $comment_id ) {

		$summary = (string) apply_filters(
			'trolltrap_collapse_summary',
			__( 'Comment collapsed by moderation — click to view', 'troll-trap' ),
			$comment_id
		);

		return sprintf(
			'<details class="trolltrap-collapsed" data-nosnippet><summary>%1$s</summary><div class="trolltrap-collapsed-content">%2$s</div></details>',
			esc_html( $summary ),
			$content
		);
	}

	/**
	 * Filter comment excerpts (Latest Comments block, Recent Comments widget)
	 * so trapped comments do not leak in plain text outside the post thread.
	 *
	 * @since 1.0.0
	 * @param string     $excerpt    The comment excerpt.
	 * @param string|int $comment_id The comment ID.
	 * @param WP_Comment $comment    The comment object.
	 * @return string
	 */
	public function comments_render_excerpt( $excerpt, $comment_id, $comment = null ) {

		if ( $this->is_admin_context() ) {
			return $excerpt;
		}

		$comment_id     = absint( $comment_id );
		$comment_obj    = $comment instanceof WP_Comment ? $comment : ( $comment_id ? get_comment( $comment_id ) : null );
		$comment_filter = $comment_id ? (string) get_comment_meta( $comment_id, '_trolltrap_filter', true ) : '';

		if ( '' === $comment_filter || 'none' === $comment_filter ) {
			return $excerpt;
		}

		if ( 'collapse' === $comment_filter ) {
			return __( '[Comment collapsed by moderation]', 'troll-trap' );
		}

		if ( 'shadow' === $comment_filter ) {
			if ( ! $comment_obj instanceof WP_Comment || ! $this->is_shadow_comment_visible_to_viewer( $comment_obj ) ) {
				return '';
			}
			return $excerpt;
		}

		if ( 'llm' === $comment_filter ) {
			$rewritten = $this->ai->cached_text( $comment_id );
			if ( null !== $rewritten ) {
				return wp_trim_words( wp_strip_all_tags( $rewritten ), 20, '&hellip;' );
			}
			$fallback = $this->ai->fallback_slug();
			if ( 'collapse' === $fallback ) {
				return __( '[Comment collapsed by moderation]', 'troll-trap' );
			}
			if ( 'shadow' === $fallback ) {
				return ( $comment_obj instanceof WP_Comment && $this->is_shadow_comment_visible_to_viewer( $comment_obj ) ) ? $excerpt : '';
			}
			return $this->apply_html_safe( $fallback, $excerpt );
		}

		return $this->apply_html_safe( $comment_filter, $excerpt );
	}

	/**
	 * Filter comments in RSS feeds (/comments/feed/) so trapped comments never
	 * leak raw text to feed subscribers.
	 *
	 * @since 1.0.0
	 * @param string $content Comment text for RSS.
	 * @return string
	 */
	public function comments_render_rss( $content ) {

		$comment_id = (int) get_comment_ID();

		if ( ! $comment_id ) {
			return $content;
		}

		$comment_filter = (string) get_comment_meta( $comment_id, '_trolltrap_filter', true );

		if ( '' === $comment_filter || 'none' === $comment_filter ) {
			return $content;
		}

		if ( 'collapse' === $comment_filter ) {
			return __( '[Comment collapsed by moderation]', 'troll-trap' );
		}

		if ( 'shadow' === $comment_filter ) {
			return '';
		}

		if ( 'llm' === $comment_filter ) {
			$rewritten = $this->ai->cached_text( $comment_id );
			if ( null !== $rewritten ) {
				return $rewritten;
			}
			$fallback = $this->ai->fallback_slug();
			if ( 'collapse' === $fallback ) {
				return __( '[Comment collapsed by moderation]', 'troll-trap' );
			}
			if ( 'shadow' === $fallback ) {
				return '';
			}
			return $this->apply_html_safe( $fallback, $content );
		}

		return $this->apply_html_safe( $comment_filter, $content );
	}

	/**
	 * Suggest privacy policy language in Tools > Privacy Policy Guide.
	 *
	 * @since 1.0.0
	 */
	public function register_privacy_policy() {

		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = '<p>' . esc_html__( 'This site uses Troll Trap for comment moderation. When a comment matches moderation rules, the plugin stores moderation metadata alongside the comment (filter applied and matched keywords). All built-in filters run locally on this server.', 'troll-trap' ) . '</p>'
			. '<p>' . esc_html__( 'If the optional AI Rewrite filter is enabled and manually assigned to a comment on WordPress 7.0 or newer, the comment text is sent through the WordPress AI Client to the AI provider configured by the site administrator under Settings > Connectors.', 'troll-trap' ) . '</p>';

		wp_add_privacy_policy_content( 'Troll Trap', wp_kses_post( $content ) );
	}

	/**
	 * Register Troll Trap's personal-data eraser for WordPress Privacy Tools.
	 *
	 * @since 1.0.0
	 * @param array $erasers Existing personal data erasers.
	 * @return array
	 */
	public function register_privacy_eraser( $erasers ) {

		$erasers['troll-trap'] = array(
			'eraser_friendly_name' => __( 'Troll Trap Moderation Metadata', 'troll-trap' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);

		return $erasers;
	}

	/**
	 * Erase Troll Trap moderation metadata stored on comments belonging to the
	 * requested email address.
	 *
	 * @since 1.0.0
	 * @param string $email_address Commenter email address.
	 * @param int    $page          Batch page number.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public function erase_personal_data( $email_address, $page = 1 ) {

		$per_page      = 100;
		$page          = max( 1, (int) $page );
		$items_removed = false;

		$comments = get_comments(
			array(
				'author_email' => $email_address,
				'number'       => $per_page,
				'offset'       => ( $page - 1 ) * $per_page,
				'status'       => 'all',
			)
		);

		$meta_keys = array(
			'_trolltrap_filter',
			'_trolltrap_match_count',
			'_trolltrap_matched_keywords',
			'_trolltrap_allowed',
			'_trolltrap_llm_text',
			'_trolltrap_llm_source_hash',
			'_trolltrap_llm_attempts',
		);

		foreach ( $comments as $comment ) {
			foreach ( $meta_keys as $key ) {
				if ( delete_comment_meta( (int) $comment->comment_ID, $key ) ) {
					$items_removed = true;
				}
			}
		}

		if ( $items_removed ) {
			$this->invalidate_stats_cache();
		}

		return array(
			'items_removed'  => $items_removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $comments ) < $per_page,
		);
	}
}
