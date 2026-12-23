<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registry of comment-obfuscation filters.
 *
 * Each filter has a slug, a human-readable name, an optional transform callback
 * (receives a string and returns a string; null means "no transformation"),
 * and a severity weight where 0 means the filter does not transform text.
 *
 * Third-party code adds filters on the 'trolltrap_register_filters' action:
 *
 *     add_action( 'trolltrap_register_filters', function ( $filters ) {
 *         $filters->register( 'rot13', 'ROT13', 'str_rot13', 2 );
 *     } );
 */
class Mahangu_Troll_Trap_Filters {

	/**
	 * Registered filters, keyed by slug.
	 *
	 * @var array[]
	 */
	private $filters = array();

	/**
	 * Built-in filter slugs that third-party registrations cannot overwrite.
	 *
	 * @var string[]
	 */
	private static $reserved = array( 'none', 'llm', 'collapse', 'shadow' );

	/**
	 * Register a filter.
	 *
	 * Reserved slugs ('none', 'llm') cannot be overwritten unless $force is
	 * true, preventing third-party code from breaking untrap or AI rendering.
	 *
	 * @param string        $slug     Unique slug; sanitized to [a-z0-9_-].
	 * @param string        $name     Human-readable, translated display name.
	 * @param callable|null $callback Transform callback, or null for an identity (no-op) filter.
	 * @param int           $severity Escalation weight; 0 means the filter does not transform text.
	 * @param bool          $force    Internal flag allowing registration of reserved slugs.
	 */
	public function register( $slug, $name, $callback = null, $severity = 1, $force = false ) {

		$slug = sanitize_key( $slug );

		if ( '' === $slug ) {
			return;
		}

		if ( ! $force && in_array( $slug, self::$reserved, true ) ) {
			return;
		}

		$this->filters[ $slug ] = array(
			'slug'     => $slug,
			'name'     => (string) $name,
			'callback' => is_callable( $callback ) ? $callback : null,
			'severity' => (int) $severity,
		);
	}

	/**
	 * Whether a filter is registered.
	 *
	 * @param string $slug Filter slug.
	 * @return bool
	 */
	public function has( $slug ) {
		return isset( $this->filters[ $slug ] );
	}

	/**
	 * Get a single registered filter.
	 *
	 * @param string $slug Filter slug.
	 * @return array|null The filter array, or null if not registered.
	 */
	public function get( $slug ) {
		return isset( $this->filters[ $slug ] ) ? $this->filters[ $slug ] : null;
	}

	/**
	 * All registered filters, keyed by slug.
	 *
	 * @return array[]
	 */
	public function all() {
		return $this->filters;
	}

	/**
	 * All registered filter slugs.
	 *
	 * @return string[]
	 */
	public function slugs() {
		return array_keys( $this->filters );
	}

	/**
	 * Filters that actually transform text (severity greater than zero).
	 * Excludes 'none'. Includes async/non-callback filters such as 'llm'.
	 *
	 * @return array[]
	 */
	public function transforming() {
		return array_filter(
			$this->filters,
			static function ( $filter ) {
				return $filter['severity'] > 0;
			}
		);
	}

	/**
	 * Synchronous, algorithmic transforming filters (those with an inline
	 * callback). Excludes 'none' and 'llm'.
	 *
	 * @return array[]
	 */
	public function algorithmic() {
		return array_filter(
			$this->transforming(),
			static function ( $filter ) {
				return null !== $filter['callback'];
			}
		);
	}

	/**
	 * Transforming filters that have not been disabled via the
	 * trolltrap_disabled_filters option. Already-assigned filters continue to
	 * work via apply() regardless of whether they appear in this list, so
	 * historical comments tagged with a disabled filter still render correctly.
	 *
	 * @return array[]
	 */
	public function enabled() {

		$disabled = (array) get_option( 'trolltrap_disabled_filters', array() );

		return array_filter(
			$this->transforming(),
			static function ( $filter ) use ( $disabled ) {
				return ! in_array( $filter['slug'], $disabled, true );
			}
		);
	}

	/**
	 * Enabled algorithmic filters eligible for automatic or bulk assignment
	 * (Default Filter, Severity Ladder, AI Fallback, Bulk "Mark as Troll",
	 * and CLI mark). Excludes 'none' and async/billable filters like 'llm'.
	 *
	 * @return array[]
	 */
	public function assignable() {

		$disabled = (array) get_option( 'trolltrap_disabled_filters', array() );

		return array_filter(
			$this->algorithmic(),
			static function ( $filter ) use ( $disabled ) {
				return ! in_array( $filter['slug'], $disabled, true );
			}
		);
	}

	/**
	 * Apply a registered filter to a string.
	 *
	 * Unknown slugs, and filters registered without a callback, return the text
	 * unchanged.
	 *
	 * @param string $slug Filter slug.
	 * @param string $text Text to transform.
	 * @return string
	 */
	public function apply( $slug, $text ) {

		$filter = $this->get( $slug );

		if ( null === $filter || null === $filter['callback'] ) {
			return $text;
		}

		return (string) call_user_func( $filter['callback'], $text );
	}
}
