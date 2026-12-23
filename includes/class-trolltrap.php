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

		// Transform the comment text before WordPress' own formatting filters
		// run (make_clickable at 9, wpautop at 30, ...). Running early means
		// the transforms see the raw comment content instead of HTML-wrapped
		// markup, so disemvowel et al. never mangle vowels inside <a> tags or
		// <p> wrappers.
		add_filter( 'comment_text', array( $this, 'comments_render' ), 8, 2 );

		// Surface the trapped state in the comment's CSS class list so themes
		// can style trapped comments distinctly (greyed out, italic, etc.).
		add_filter( 'comment_class', array( $this, 'comment_css_classes' ), 10, 3 );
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
			1 => 'piglatin',
			2 => 'reverse',
			3 => 'disemvowel',
		);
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
	 * Tag a newly inserted comment if it matches the Comment Graylist.
	 *
	 * Hooks into 'wp_insert_comment' and skips comments already marked as
	 * spam or trash (such as spam caught by Akismet via pre_comment_approved),
	 * so spam stays in the Spam queue without inflating trapped stats or
	 * triggering unnecessary work.
	 *
	 * @since 0.1.0
	 * @param int $comment_id The ID of the newly inserted comment.
	 */
	public function comments_tag( $comment_id ) {

		$comment = get_comment( $comment_id );

		if ( ! $comment ) {
			return;
		}

		// Coexist cleanly with Akismet and WordPress spam/trash queues:
		// do not tag or trap comments already routed to spam or trash.
		if ( self::is_ignored_comment_status( $comment ) ) {
			return;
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
			update_comment_meta( $comment_id, '_trolltrap_match_count', 0 );
			update_comment_meta( $comment_id, '_trolltrap_matched_keywords', array() );
			update_comment_meta( $comment_id, '_trolltrap_allowed', $allow_hit );
			return;
		}

		delete_comment_meta( $comment_id, '_trolltrap_allowed' );

		$matched     = self::match_keywords( $comment, self::words_from_option() );
		$match_count = count( $matched );

		update_comment_meta( $comment_id, '_trolltrap_filter', $this->resolve_filter( $match_count ) );
		update_comment_meta( $comment_id, '_trolltrap_match_count', $match_count );
		update_comment_meta( $comment_id, '_trolltrap_matched_keywords', $matched );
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

		foreach ( (array) $words as $word ) {
			$word = trim( (string) $word );

			if ( '' === $word ) {
				continue;
			}

			// Escape so a '#' in the keyword cannot break the pattern delimiter.
			// The 'i' flag is case-insensitive and the 'u' flag makes PCRE treat
			// the subject and pattern as UTF-8, so Unicode case-folding works
			// for accented letters as well as plain ASCII.
			$pattern = '#' . preg_quote( $word, '#' ) . '#iu';

			foreach ( (array) $fields as $field ) {
				if ( ! isset( $comment->$field ) ) {
					continue;
				}
				if ( preg_match( $pattern, (string) $comment->$field ) ) {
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
	 * spoofed substring.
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

		foreach ( (array) $entries as $entry ) {
			$entry = trim( (string) $entry );

			if ( '' === $entry ) {
				continue;
			}

			// 1. Email address: exact case-insensitive match against comment_author_email only.
			if ( false !== strpos( $entry, '@' ) ) {
				if ( '' !== $author_email && 0 === strcasecmp( $author_email, $entry ) ) {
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
	 * Filter a comment's displayed text according to its stored filter.
	 *
	 * Hooks into 'comment_text' at priority 8, ahead of WordPress' own
	 * formatting filters, so transforms operate on the raw comment content.
	 *
	 * @since 0.1.0
	 * @param string          $content The comment text.
	 * @param WP_Comment|null $comment The comment object, when supplied by the caller.
	 * @return string
	 */
	public function comments_render( $content, $comment = null ) {

		// Leave the comment untouched in the admin (e.g. edit-comments.php).
		// is_admin() is also true for admin-ajax.php, but AJAX handlers on the
		// front end (load-more-comments, infinite scroll, AJAX comment replies)
		// render comments for readers, so only skip the wp-admin screen context,
		// not AJAX requests.
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $content;
		}

		// The Comments block and the REST API pass the comment as an argument
		// but do not set the global $comment that get_comment_ID() relies on,
		// so prefer the passed object and only fall back to the global.
		$comment_id = $comment instanceof WP_Comment ? $comment->comment_ID : get_comment_ID();

		$comment_filter = get_comment_meta( $comment_id, '_trolltrap_filter', true );

		// The AI filter serves a cached rewrite; while that is still pending
		// (or if the request failed) it falls back to an algorithmic filter.
		if ( 'llm' === $comment_filter ) {
			$rewritten = $this->ai->cached_text( $comment_id );
			if ( null !== $rewritten ) {
				return $rewritten;
			}
			return $this->filters->apply( $this->ai->fallback_slug(), $content );
		}

		return $this->filters->apply( $comment_filter, $content );
	}
}
