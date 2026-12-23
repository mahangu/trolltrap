<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Settings->Discussion and Comments panel setup class.

class Mahangu_Troll_Trap_Settings {

	/**
	 * The filter registry.
	 *
	 * @var Mahangu_Troll_Trap_Filters
	 */
	private $filters;


	public function __construct( $filters ) {

		$this->filters = $filters;

		// Register and render settings on Settings > Discussion page.
		add_action( 'admin_init', array( $this, 'settings_register' ) );

		// Setup custom 'Troll Trap Filter' column on the Comments panel.
		add_action( 'manage_comments_custom_column', array( $this, 'admin_column_output' ), 10, 2 );
		add_filter( 'manage_edit-comments_columns', array( $this, 'admin_column_setup' ) );

		add_filter( 'bulk_actions-edit-comments', array( $this, 'register_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-comments', array( $this, 'handle_bulk_actions' ), 1, 3 );

		add_action( 'admin_notices', array( $this, 'handle_bulk_actions_notice' ) );

		// POST endpoint for per-comment filter changes (replaces in-place GET handling).
		add_action( 'admin_post_trolltrap_set_filter', array( $this, 'handle_set_filter' ) );

		// POST endpoint for "Regenerate AI rewrite" per-comment button.
		add_action( 'admin_post_trolltrap_regenerate_ai', array( $this, 'handle_regenerate_ai' ) );

		// AJAX endpoints for in-place filter updates and 1-click author graylisting.
		add_action( 'wp_ajax_trolltrap_set_filter', array( $this, 'ajax_set_filter' ) );
		add_action( 'wp_ajax_trolltrap_graylist_author', array( $this, 'ajax_graylist_author' ) );

		// "Trapped" filter tab on edit-comments.php for fast high-volume triage.
		add_filter( 'views_edit-comments', array( $this, 'add_trapped_comment_view' ) );
		add_action( 'pre_get_comments', array( $this, 'filter_trapped_comments_query' ) );

		// Render one shared hidden POST form outside edit-comments.php's
		// #comments-form so we never nest <form> tags inside the table.
		add_action( 'admin_footer-edit-comments.php', array( $this, 'render_comments_action_form' ) );

		// Troll Trap stats widget on the admin Dashboard.
		add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
	}


	/**
	 * Register the Troll Trap dashboard widget. Visible to anyone who can
	 * moderate comments, so editors and admins see the same stats.
	 */
	public function register_dashboard_widget() {

		if ( ! current_user_can( 'moderate_comments' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			'trolltrap_dashboard',
			__( 'Troll Trap', 'troll-trap' ),
			array( $this, 'render_dashboard_widget' )
		);
	}


	/**
	 * Fetch cached trapped and allowlisted comment counts, excluding spam and
	 * trashed comments so Akismet spam never inflates trapped totals.
	 *
	 * Cached in the 'trolltrap_dashboard_stats' transient for 5 minutes and
	 * invalidated automatically whenever filters or comment statuses change.
	 *
	 * @return array{rows:array[],allowlisted:int,total_trapped:int}
	 */
	public function get_stats() {

		$cached = get_transient( 'trolltrap_dashboard_stats' );
		if ( is_array( $cached ) && isset( $cached['rows'], $cached['allowlisted'], $cached['total_trapped'] ) ) {
			return $cached;
		}

		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_value AS filter_slug, COUNT(*) AS comment_count FROM {$wpdb->commentmeta} m INNER JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE m.meta_key = %s AND m.meta_value NOT IN ( '', %s ) AND c.comment_approved NOT IN ( 'spam', 'trash', 'post-trashed' ) GROUP BY m.meta_value ORDER BY comment_count DESC",
				'_trolltrap_filter',
				'none'
			),
			ARRAY_A
		);

		$allowlisted = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->commentmeta} m INNER JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE m.meta_key = %s AND c.comment_approved NOT IN ( 'spam', 'trash', 'post-trashed' )",
				'_trolltrap_allowed'
			)
		);

		$total_trapped = 0;
		foreach ( (array) $rows as $row ) {
			$total_trapped += (int) $row['comment_count'];
		}

		$stats = array(
			'rows'          => is_array( $rows ) ? $rows : array(),
			'allowlisted'   => $allowlisted,
			'total_trapped' => $total_trapped,
		);

		set_transient( 'trolltrap_dashboard_stats', $stats, 5 * MINUTE_IN_SECONDS );

		return $stats;
	}


	/**
	 * Add a "Trapped (N)" view tab to edit-comments.php so moderators can
	 * triage trapped comments in one click.
	 *
	 * @param array<string,string> $views Existing comment list view links.
	 * @return array<string,string>
	 */
	public function add_trapped_comment_view( $views ) {

		if ( ! current_user_can( 'moderate_comments' ) ) {
			return $views;
		}

		$stats = $this->get_stats();
		$count = (int) $stats['total_trapped'];

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selector on edit-comments.php.
		$is_current = isset( $_GET['trolltrap_status'] ) && 'trapped' === sanitize_key( wp_unslash( $_GET['trolltrap_status'] ) );

		if ( $is_current && isset( $views['all'] ) ) {
			$views['all'] = str_replace( array( ' class="current"', ' aria-current="page"' ), '', $views['all'] );
		}

		$url   = admin_url( 'edit-comments.php?trolltrap_status=trapped' );
		$attrs = $is_current ? ' class="current" aria-current="page"' : '';

		$views['trolltrap_trapped'] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(<span class="trapped-count">%4$s</span>)</span></a>',
			esc_url( $url ),
			$attrs,
			esc_html__( 'Trapped', 'troll-trap' ),
			esc_html( number_format_i18n( $count ) )
		);

		return $views;
	}


	/**
	 * Filter the edit-comments.php query to trapped comments when the
	 * "Trapped" view tab (?trolltrap_status=trapped) is active.
	 *
	 * @param WP_Comment_Query $query The comment query being prepared.
	 */
	public function filter_trapped_comments_query( $query ) {

		if ( ! is_admin() || ! current_user_can( 'moderate_comments' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selector on edit-comments.php.
		if ( ! isset( $_GET['trolltrap_status'] ) || 'trapped' !== sanitize_key( wp_unslash( $_GET['trolltrap_status'] ) ) ) {
			return;
		}

		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && 'edit-comments' !== $screen->id ) {
				return;
			}
		}

		$meta_query   = isset( $query->query_vars['meta_query'] ) && is_array( $query->query_vars['meta_query'] )
			? $query->query_vars['meta_query']
			: array();
		$meta_query[] = array(
			'key'     => '_trolltrap_filter',
			'value'   => array( '', 'none' ),
			'compare' => 'NOT IN',
		);

		$query->query_vars['meta_query'] = $meta_query;
	}


	/**
	 * Render the Troll Trap dashboard widget body using cached stats.
	 */
	public function render_dashboard_widget() {

		$stats         = $this->get_stats();
		$rows          = $stats['rows'];
		$allowlisted   = (int) $stats['allowlisted'];
		$total_trapped = (int) $stats['total_trapped'];

		printf(
			'<p style="font-size: 1.1em; margin-top: 0;"><strong>%s</strong></p>',
			esc_html(
				sprintf(
					/* translators: %s: number of trapped comments. */
					_n( '%s comment is currently trapped.', '%s comments are currently trapped.', $total_trapped, 'troll-trap' ),
					number_format_i18n( $total_trapped )
				)
			)
		);

		if ( ! empty( $rows ) ) {
			print '<ul style="margin: 0 0 1em 0;">';
			foreach ( $rows as $row ) {
				$slug   = (string) $row['filter_slug'];
				$count  = (int) $row['comment_count'];
				$filter = $this->filters->get( $slug );
				$name   = ( $filter && isset( $filter['name'] ) ) ? (string) $filter['name'] : $slug;

				printf(
					'<li style="margin: 2px 0;">%1$s &mdash; %2$s</li>',
					esc_html( $name ),
					esc_html( number_format_i18n( $count ) )
				);
			}
			print '</ul>';
		}

		if ( $allowlisted > 0 ) {
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: number of allowlisted comments. */
						_n( '%s comment has been allowlisted.', '%s comments have been allowlisted.', $allowlisted, 'troll-trap' ),
						number_format_i18n( $allowlisted )
					)
				)
			);
		}

		printf(
			'<p><a href="%1$s">%2$s</a> &nbsp;|&nbsp; <a href="%3$s">%4$s</a></p>',
			esc_url( admin_url( 'edit-comments.php?trolltrap_status=trapped' ) ),
			esc_html__( 'Review trapped comments', 'troll-trap' ),
			esc_url( admin_url( 'options-discussion.php#trolltrap' ) ),
			esc_html__( 'Settings', 'troll-trap' )
		);
	}



	public function settings_register() {

		add_settings_section(
			'trolltrap',
			__( 'Troll Trap', 'troll-trap' ),
			array( $this, 'settings_description' ),
			'discussion'
		);

		register_setting(
			'discussion',
			'trolltrap_words',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				'default'           => '',
			)
		);

		add_settings_field(
			'trolltrap_words',
			__( 'Comment Graylist', 'troll-trap' ),
			array( $this, 'settings_form_words' ),
			'discussion',
			'trolltrap'
		);

		register_setting(
			'discussion',
			'trolltrap_allowed',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				'default'           => '',
			)
		);

		add_settings_field(
			'trolltrap_allowed',
			__( 'Comment Allowlist', 'troll-trap' ),
			array( $this, 'settings_form_allowed' ),
			'discussion',
			'trolltrap'
		);

		register_setting(
			'discussion',
			'trolltrap_default_filter',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_default_filter' ),
				'default'           => 'piglatin',
			)
		);

		add_settings_field(
			'trolltrap_default_filter',
			__( 'Default Filter', 'troll-trap' ),
			array( $this, 'settings_form_default_filter' ),
			'discussion',
			'trolltrap'
		);

		register_setting(
			'discussion',
			'trolltrap_disabled_filters',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_disabled_filters' ),
				'default'           => array(),
			)
		);

		add_settings_field(
			'trolltrap_disabled_filters',
			__( 'Disabled Filters', 'troll-trap' ),
			array( $this, 'settings_form_disabled_filters' ),
			'discussion',
			'trolltrap'
		);

		register_setting(
			'discussion',
			'trolltrap_graduated_enabled',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_graduated_enabled' ),
				'default'           => '0',
			)
		);

		register_setting(
			'discussion',
			'trolltrap_severity_ladder',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_severity_ladder' ),
				'default'           => Mahangu_Troll_Trap::default_severity_ladder(),
			)
		);

		add_settings_field(
			'trolltrap_graduated_severity',
			__( 'Graduated Severity', 'troll-trap' ),
			array( $this, 'settings_form_graduated' ),
			'discussion',
			'trolltrap'
		);

		register_setting(
			'discussion',
			'trolltrap_show_notice',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_show_notice' ),
				'default'           => '1',
			)
		);

		add_settings_field(
			'trolltrap_show_notice',
			__( 'Front-end Moderation Notice', 'troll-trap' ),
			array( $this, 'settings_form_show_notice' ),
			'discussion',
			'trolltrap'
		);
	}


	public function settings_description() {

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Options for the Troll Trap plugin.', 'troll-trap' )
		);
	}


	public function sanitize_default_filter( $value ) {

		$value   = sanitize_key( (string) $value );
		$allowed = array_keys( $this->filters->algorithmic() );

		return in_array( $value, $allowed, true ) ? $value : 'piglatin';
	}


	/**
	 * Sanitize the disabled-filters list: keep only slugs of currently
	 * registered algorithmic filters, and always leave at least one filter
	 * enabled so Default Filter, Severity Ladder, and AI Fallback never become
	 * empty.
	 *
	 * @param mixed $value Raw option value.
	 * @return string[]
	 */
	public function sanitize_disabled_filters( $value ) {

		if ( ! is_array( $value ) ) {
			return array();
		}

		$known = array_keys( $this->filters->algorithmic() );
		$out   = array();

		foreach ( $value as $slug ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug && in_array( $slug, $known, true ) && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}

		// Never allow every algorithmic filter to be disabled at once.
		if ( ! empty( $known ) && count( $out ) >= count( $known ) ) {
			$keep = (string) get_option( 'trolltrap_default_filter', 'piglatin' );
			if ( ! in_array( $keep, $known, true ) ) {
				$keep = $known[0];
			}
			$out = array_values( array_diff( $out, array( $keep ) ) );
		}

		return $out;
	}


	/**
	 * Sanitize the graduated-severity toggle to '1' or '0'.
	 *
	 * @param mixed $value Raw option value.
	 * @return string
	 */
	public function sanitize_graduated_enabled( $value ) {

		return ( '1' === (string) $value ) ? '1' : '0';
	}


	/**
	 * Sanitize the front-end moderation notice toggle to '1' or '0'.
	 *
	 * @param mixed $value Raw option value.
	 * @return string
	 */
	public function sanitize_show_notice( $value ) {

		return ( '1' === (string) $value ) ? '1' : '0';
	}


	/**
	 * Sanitize the graduated-severity ladder: each of the three rungs must map
	 * to a registered algorithmic filter, falling back to the default ladder.
	 *
	 * @param mixed $value Raw option value.
	 * @return array<int,string>
	 */
	public function sanitize_severity_ladder( $value ) {

		$allowed = array_keys( $this->filters->algorithmic() );
		$default = Mahangu_Troll_Trap::default_severity_ladder();
		$clean   = array();

		foreach ( array( 1, 2, 3 ) as $rung ) {
			$slug           = ( is_array( $value ) && isset( $value[ $rung ] ) ) ? sanitize_key( (string) $value[ $rung ] ) : '';
			$clean[ $rung ] = in_array( $slug, $allowed, true ) ? $slug : $default[ $rung ];
		}

		return $clean;
	}


	public function settings_form_words() {

		printf(
			'<p><label for="trolltrap_words">%s</label></p>',
			esc_html__( 'When a comment contains any of these words in its content, author name, URL, email, IP address, or user agent, the default Troll Trap filter will be applied to it. One word or IP per line. It matches inside words, so “press” will match “WordPress”.', 'troll-trap' )
		);

		printf(
			'<textarea name="trolltrap_words" rows="10" cols="50" class="large-text code">%s</textarea>',
			esc_textarea( get_option( 'trolltrap_words', '' ) )
		);
	}


	public function settings_form_allowed() {

		printf(
			'<p><label for="trolltrap_allowed">%s</label></p>',
			esc_html__( 'Trusted email addresses, IP addresses, URLs, or author names that should never be trapped. Each line is matched exactly against its own author field — never against the comment body or User-Agent header. Note: comment author fields are not verified authentication, so prefer IP addresses or private identifiers when possible. One entry per line.', 'troll-trap' )
		);

		printf(
			'<textarea name="trolltrap_allowed" rows="6" cols="50" class="large-text code">%s</textarea>',
			esc_textarea( get_option( 'trolltrap_allowed', '' ) )
		);
	}


	public function settings_form_disabled_filters() {

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Hide individual filters from the Default Filter, Severity Ladder, AI Fallback, and Mark-as-Troll choices. Previously-assigned filters keep rendering for already-trapped comments, so disabling here just narrows the choices available going forward.', 'troll-trap' )
		);

		printf(
			'<p class="description" style="margin-top: 4px;">%s</p>',
			esc_html__( 'Accessibility note: Zalgo stacks combining diacritical marks that can disrupt screen readers. Troll Trap hides garbled text from assistive tech with aria-hidden="true", and sites prioritizing strict accessibility may prefer disabling Zalgo.', 'troll-trap' )
		);

		$disabled = (array) get_option( 'trolltrap_disabled_filters', array() );

		// Hidden field so an empty submission (all boxes unchecked) still
		// posts a value and clears the option, instead of leaving the
		// previous selection in place.
		print '<input type="hidden" name="trolltrap_disabled_filters[]" value="">';

		foreach ( $this->filters->algorithmic() as $filter ) {

			$is_disabled = in_array( $filter['slug'], $disabled, true );

			printf(
				'<p style="margin: 4px 0;"><label><input type="checkbox" name="trolltrap_disabled_filters[]" value="%1$s"%2$s> %3$s</label></p>',
				esc_attr( $filter['slug'] ),
				$is_disabled ? ' checked="checked"' : '',
				esc_html( $filter['name'] )
			);
		}
	}


	public function settings_form_default_filter() {

		$stored_filter = esc_attr( get_option( 'trolltrap_default_filter', 'piglatin' ) );

		printf(
			'<p><label for="trolltrap_default_filter">%s</label></p>',
			esc_html__( 'Choose which filter is applied to comments by default. You can change the filter for an individual comment from the Comments screen.', 'troll-trap' )
		);

		printf(
			'<p class="description" style="margin-bottom: 6px;">%s</p>',
			esc_html__( 'For brand-safe moderation, use Collapse (disclosure) to tuck flagged comments behind an accessible toggle, or Shadow-hide (author only) to hide them from everyone except the original author and moderators (Shadow-hide works best when full-page caching bypasses WordPress comment_author_* cookies).', 'troll-trap' )
		);

		print '<select name="trolltrap_default_filter" id="trolltrap_default_filter" style="display: block;">';

		foreach ( $this->filters->assignable() as $filter ) {

			if ( $filter['slug'] === $stored_filter ) {

				printf(
					'<option value="%1$s" selected="selected">%2$s</option>',
					esc_attr( $filter['slug'] ),
					esc_html( $filter['name'] )
				);

			} else {

				printf(
					'<option value="%1$s">%2$s</option>',
					esc_attr( $filter['slug'] ),
					esc_html( $filter['name'] )
				);

			}
		}

		print '</select>';

		$this->render_filter_preview_table();
	}


	/**
	 * Render a preview table showing each assignable filter applied to a
	 * sample sentence. Helps administrators pick a default filter without
	 * having to trap a comment to see what each one does.
	 */
	private function render_filter_preview_table() {

		// Reuse the AI feature's test sample as the single source so the
		// filter previews and the AI test rewrite never drift apart.
		$sample = mahangu_troll_trap()->ai->test_sample();

		printf(
			'<p class="description" style="margin-top: 1em;">%1$s <em>%2$s</em></p>',
			esc_html__( 'Preview of each filter, applied to:', 'troll-trap' ),
			esc_html( $sample )
		);

		print '<table class="widefat striped" style="max-width: 720px; margin-top: 0.5em;">';
		printf(
			'<thead><tr><th>%1$s</th><th>%2$s</th></tr></thead><tbody>',
			esc_html__( 'Filter', 'troll-trap' ),
			esc_html__( 'Preview', 'troll-trap' )
		);

		foreach ( $this->filters->assignable() as $filter ) {

			if ( null === $filter['callback'] ) {
				continue;
			}

			printf(
				'<tr><td><strong>%1$s</strong></td><td><code style="word-break: break-word;">%2$s</code></td></tr>',
				esc_html( $filter['name'] ),
				esc_html( $this->filters->apply( $filter['slug'], $sample ) )
			);
		}

		print '</tbody></table>';
	}


	public function settings_form_graduated() {

		$enabled = (string) get_option( 'trolltrap_graduated_enabled', '0' );
		$ladder  = get_option( 'trolltrap_severity_ladder', Mahangu_Troll_Trap::default_severity_ladder() );

		if ( ! is_array( $ladder ) ) {
			$ladder = Mahangu_Troll_Trap::default_severity_ladder();
		}

		// A hidden field guarantees a value posts even when the box is unchecked.
		print '<input type="hidden" name="trolltrap_graduated_enabled" value="0">';

		if ( '1' === $enabled ) {
			print '<p><label><input type="checkbox" name="trolltrap_graduated_enabled" value="1" checked="checked"> ';
		} else {
			print '<p><label><input type="checkbox" name="trolltrap_graduated_enabled" value="1"> ';
		}

		print esc_html__( 'Escalate the filter with the number of graylist keywords a comment matches, instead of always using the Default Filter.', 'troll-trap' );
		print '</label></p>';

		$rungs = array(
			1 => __( '1 matched keyword', 'troll-trap' ),
			2 => __( '2 matched keywords', 'troll-trap' ),
			3 => __( '3 or more matched keywords', 'troll-trap' ),
		);

		foreach ( $rungs as $rung => $label ) {

			$selected_slug = isset( $ladder[ $rung ] ) ? $ladder[ $rung ] : '';

			printf( '<p><label>%s &nbsp;&rarr;&nbsp; ', esc_html( $label ) );
			printf( '<select name="trolltrap_severity_ladder[%d]">', (int) $rung );

			foreach ( $this->filters->assignable() as $filter ) {
				if ( $filter['slug'] === $selected_slug ) {
					printf(
						'<option value="%1$s" selected="selected">%2$s</option>',
						esc_attr( $filter['slug'] ),
						esc_html( $filter['name'] )
					);
				} else {
					printf(
						'<option value="%1$s">%2$s</option>',
						esc_attr( $filter['slug'] ),
						esc_html( $filter['name'] )
					);
				}
			}

			print '</select></label></p>';
		}
	}


	public function settings_form_show_notice() {

		$show_notice = (string) get_option( 'trolltrap_show_notice', '1' );

		print '<input type="hidden" name="trolltrap_show_notice" value="0">';

		if ( '1' === $show_notice ) {
			print '<p><label><input type="checkbox" name="trolltrap_show_notice" value="1" checked="checked"> ';
		} else {
			print '<p><label><input type="checkbox" name="trolltrap_show_notice" value="1"> ';
		}

		print esc_html__( 'Show a visible moderation notice above obfuscated or AI-rewritten comments (recommended for transparency and accessibility).', 'troll-trap' );
		print '</label></p>';
		printf(
			'<p class="description">%s</p>',
			esc_html__( 'When unchecked, the notice is hidden visually but remains available to screen readers, and trapped comments still include data-nosnippet so obfuscated text is excluded from search snippets.', 'troll-trap' )
		);
	}


	public function register_bulk_actions( $bulk_actions ) {
		$bulk_actions['mark_as_troll'] = __( 'Mark as Troll', 'troll-trap' );
		$bulk_actions['untrap']        = __( 'Untrap (clear filter)', 'troll-trap' );
		$bulk_actions['reevaluate']    = __( 'Re-evaluate against graylist', 'troll-trap' );
		return $bulk_actions;
	}


	public function handle_bulk_actions( $redirect_to, $doaction, $comment_ids ) {

		if ( 'mark_as_troll' !== $doaction && 'untrap' !== $doaction && 'reevaluate' !== $doaction ) {
			return $redirect_to;
		}

		if ( ! current_user_can( 'moderate_comments' ) ) {
			return $redirect_to;
		}

		// Core's edit-comments.php already verifies the 'bulk-comments' nonce
		// before this filter fires; re-checking signals intent and protects
		// any caller that invokes the filter directly.
		check_admin_referer( 'bulk-comments' );

		if ( 'mark_as_troll' === $doaction ) {

			$default_filter = $this->resolve_default_assignable_filter();

			foreach ( $comment_ids as $comment_id ) {
				$cid = absint( $comment_id );
				if ( $cid ) {
					update_comment_meta( $cid, '_trolltrap_filter', $default_filter );
					delete_comment_meta( $cid, '_trolltrap_allowed' );
					Mahangu_Troll_Trap::notify_filter_changed( $cid, $default_filter );
				}
			}

			return add_query_arg( 'bulk_troll_comments', count( $comment_ids ), $redirect_to );
		}

		if ( 'reevaluate' === $doaction ) {

			$tt = mahangu_troll_trap();

			foreach ( $comment_ids as $comment_id ) {
				$cid = absint( $comment_id );
				if ( $cid && get_comment( $cid ) ) {
					// Drop any cached AI rewrite so it gets regenerated for
					// the current content if the comment is re-tagged 'llm',
					// and so a stale rewrite cannot survive a move off 'llm'.
					delete_comment_meta( $cid, '_trolltrap_llm_text' );
					delete_comment_meta( $cid, '_trolltrap_llm_source_hash' );
					delete_comment_meta( $cid, '_trolltrap_llm_attempts' );
					$tt->comments_tag( $cid );
				}
			}

			return add_query_arg( 'bulk_reevaluate_comments', count( $comment_ids ), $redirect_to );
		}

		// 'untrap' — clear the filter on selected comments.
		foreach ( $comment_ids as $comment_id ) {
			$cid = absint( $comment_id );
			if ( $cid ) {
				update_comment_meta( $cid, '_trolltrap_filter', 'none' );
				Mahangu_Troll_Trap::notify_filter_changed( $cid, 'none' );
			}
		}

		return add_query_arg( 'bulk_untrap_comments', count( $comment_ids ), $redirect_to );
	}


	public function handle_bulk_actions_notice() {

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only counts for a post-redirect admin notice; the originating bulk action verified the nonce.
		$trolled     = isset( $_REQUEST['bulk_troll_comments'] ) ? intval( $_REQUEST['bulk_troll_comments'] ) : 0;
		$untrapped   = isset( $_REQUEST['bulk_untrap_comments'] ) ? intval( $_REQUEST['bulk_untrap_comments'] ) : 0;
		$reevaluated = isset( $_REQUEST['bulk_reevaluate_comments'] ) ? intval( $_REQUEST['bulk_reevaluate_comments'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $trolled > 0 ) {
			printf(
				'<div id="message" class="updated fade"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of comments. */
						_n(
							'Marked %s comment as Troll.',
							'Marked %s comments as Troll.',
							$trolled,
							'troll-trap'
						),
						number_format_i18n( $trolled )
					)
				)
			);
		}

		if ( $untrapped > 0 ) {
			printf(
				'<div id="message" class="updated fade"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of comments. */
						_n(
							'Untrapped %s comment.',
							'Untrapped %s comments.',
							$untrapped,
							'troll-trap'
						),
						number_format_i18n( $untrapped )
					)
				)
			);
		}

		if ( $reevaluated > 0 ) {
			printf(
				'<div id="message" class="updated fade"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of comments. */
						_n(
							'Re-evaluated %s comment against the graylist.',
							'Re-evaluated %s comments against the graylist.',
							$reevaluated,
							'troll-trap'
						),
						number_format_i18n( $reevaluated )
					)
				)
			);
		}
	}


	public function admin_column_setup( $columns ) {

		$columns['trolltrap'] = __( 'Troll Trap Filter', 'troll-trap' );
		return $columns;
	}


	public function admin_column_output( $colname, $comment_id ) {

		if ( 'trolltrap' !== $colname ) {
			return;
		}

		$comment_id   = absint( $comment_id );
		$comment_meta = (string) get_comment_meta( $comment_id, '_trolltrap_filter', true );
		if ( '' === $comment_meta ) {
			$comment_meta = 'none';
		}

		$is_trapped   = ( 'none' !== $comment_meta );
		$can_moderate = current_user_can( 'moderate_comments' );
		$allowed_hits = get_comment_meta( $comment_id, '_trolltrap_allowed', true );
		$comment      = get_comment( $comment_id );

		print '<div class="trolltrap-column-controls">';

		printf(
			'<span class="trolltrap-status-badge" style="%1$s">%2$s</span>',
			esc_attr(
				$is_trapped
					? 'display: inline-block; margin-bottom: 4px; padding: 1px 6px; border-radius: 3px; background: #fcf0f1; color: #8a2424; border: 1px solid #d63638; font-size: 11px; font-weight: 600;'
					: 'display: none; margin-bottom: 4px; padding: 1px 6px; border-radius: 3px; background: #fcf0f1; color: #8a2424; border: 1px solid #d63638; font-size: 11px; font-weight: 600;'
			),
			$is_trapped ? esc_html__( 'Trapped', 'troll-trap' ) : ''
		);

		if ( $can_moderate ) {
			$set_nonce = wp_create_nonce( 'trolltrap_set_filter_' . $comment_id );
			$style     = $is_trapped ? 'border: 1px solid #d63638; max-width: 100%;' : 'max-width: 100%;';
			/* translators: %d: comment ID. */
			$select_label = sprintf( __( 'Troll Trap filter for comment %d', 'troll-trap' ), $comment_id );

			// Render without a nested <form> tag: WordPress wraps edit-comments.php's
			// table in <form id="comments-form">, and HTML5 forbids nested forms.
			// Changes submit via explicit Apply button (WCAG 3.2.2) over AJAX with
			// graceful fallback to the shared hidden POST form in admin_footer.
			print '<div style="display: flex; flex-wrap: wrap; gap: 4px; align-items: center;">';
			printf(
				'<select class="trolltrap-filter-select" aria-label="%1$s" data-comment-id="%2$d" data-nonce="%3$s" style="%4$s">',
				esc_attr( $select_label ),
				(int) $comment_id,
				esc_attr( $set_nonce ),
				esc_attr( $style )
			);

			foreach ( $this->filters->all() as $filter ) {

				if ( $filter['slug'] === $comment_meta ) {

					printf(
						'<option value="%1$s" selected="selected">%2$s</option>',
						esc_attr( $filter['slug'] ),
						esc_html( $filter['name'] )
					);

				} else {

					printf(
						'<option value="%1$s">%2$s</option>',
						esc_attr( $filter['slug'] ),
						esc_html( $filter['name'] )
					);

				}
			}

			print '</select>';
			printf(
				'<button type="button" class="button button-small trolltrap-apply-filter" data-comment-id="%1$d" data-nonce="%2$s">%3$s</button>',
				(int) $comment_id,
				esc_attr( $set_nonce ),
				esc_html__( 'Apply', 'troll-trap' )
			);
			print '</div>';
			print '<span class="trolltrap-ajax-status description" aria-live="polite" style="display: block; margin-top: 2px;"></span>';
		} else {
			$filter = $this->filters->get( $comment_meta );
			$label  = ( $filter && isset( $filter['name'] ) ) ? (string) $filter['name'] : $comment_meta;
			printf( '<div><span>%s</span></div>', esc_html( $label ) );
		}

		$match_count      = (int) get_comment_meta( $comment_id, '_trolltrap_match_count', true );
		$matched_keywords = get_comment_meta( $comment_id, '_trolltrap_matched_keywords', true );

		if ( is_array( $allowed_hits ) && ! empty( $allowed_hits ) ) {
			printf(
				'<p class="description" style="margin: 4px 0 0;">%1$s <code>%2$s</code></p>',
				esc_html__( 'Allowlisted by:', 'troll-trap' ),
				esc_html( implode( ', ', $allowed_hits ) )
			);
		} elseif ( is_array( $matched_keywords ) && ! empty( $matched_keywords ) ) {
			printf(
				'<p class="description" style="margin: 4px 0 0;">%1$s <code>%2$s</code></p>',
				esc_html__( 'Matched graylist keywords:', 'troll-trap' ),
				esc_html( implode( ', ', $matched_keywords ) )
			);
		} elseif ( $match_count > 0 ) {
			printf(
				'<p class="description" style="margin: 4px 0 0;">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: number of graylist keywords matched. */
						_n(
							'Matched %s graylist keyword.',
							'Matched %s graylist keywords.',
							$match_count,
							'troll-trap'
						),
						number_format_i18n( $match_count )
					)
				)
			);
		}

		if ( $can_moderate && $comment && empty( $allowed_hits ) ) {
			$is_moderator = ! empty( $comment->user_id ) && user_can( (int) $comment->user_id, 'moderate_comments' );
			$author_token = $this->graylist_token_for_comment( $comment );

			if ( ! $is_moderator && '' !== $author_token ) {
				$graylist_nonce = wp_create_nonce( 'trolltrap_graylist_author_' . $comment_id );
				printf(
					'<p style="margin: 4px 0 0;"><button type="button" class="button-link trolltrap-graylist-author" data-comment-id="%1$d" data-nonce="%2$s" style="color: #b32d2e;">%3$s</button></p>',
					(int) $comment_id,
					esc_attr( $graylist_nonce ),
					esc_html__( 'Graylist author', 'troll-trap' )
				);
			}
		}

		if ( 'llm' === $comment_meta ) {

			$tt         = mahangu_troll_trap();
			$has_cache  = ( $tt && $tt->ai && null !== $tt->ai->cached_text( $comment_id ) );
			$has_failed = ( $tt && $tt->ai && $tt->ai->has_failed( $comment_id ) );

			if ( $has_cache ) {
				$status = __( 'AI rewrite ready.', 'troll-trap' );
			} elseif ( $has_failed ) {
				$status = __( 'AI rewrite failed after retries; showing the fallback filter. Use Regenerate to try again.', 'troll-trap' );
			} else {
				$status = __( 'AI rewrite pending; showing the fallback filter.', 'troll-trap' );
			}

			printf(
				'<p class="description" style="margin: 4px 0 0;">%s</p>',
				esc_html( $status )
			);

			if ( $can_moderate && ( $has_cache || $has_failed ) ) {
				$regen_nonce = wp_create_nonce( 'trolltrap_regenerate_ai_' . $comment_id );
				printf(
					'<p style="margin: 4px 0 0;"><button type="button" class="button-link trolltrap-regenerate-ai" data-comment-id="%1$d" data-nonce="%2$s">%3$s</button></p>',
					(int) $comment_id,
					esc_attr( $regen_nonce ),
					esc_html__( 'Regenerate AI rewrite', 'troll-trap' )
				);
			}
		}

		print '</div>';
	}


	/**
	 * Render a single shared hidden POST form in the edit-comments.php footer
	 * (outside Core's #comments-form) plus a small event-delegation script for
	 * AJAX filter updates, 1-click author graylisting, and AI regeneration.
	 *
	 * Prevents invalid nested <form> tags inside the Comments table, keeping
	 * both row-1 controls and Bulk Actions working across all rows.
	 */
	public function render_comments_action_form() {

		if ( ! current_user_can( 'moderate_comments' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only pagination/filter values used to rebuild the return URL.
		$paged            = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 0;
		$p                = isset( $_GET['p'] ) ? absint( $_GET['p'] ) : 0;
		$comment_status   = isset( $_GET['comment_status'] ) ? sanitize_key( wp_unslash( $_GET['comment_status'] ) ) : '';
		$trolltrap_status = isset( $_GET['trolltrap_status'] ) ? sanitize_key( wp_unslash( $_GET['trolltrap_status'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		printf(
			'<form id="trolltrap-comment-action-form" method="POST" action="%s" style="display: none;">',
			esc_url( admin_url( 'admin-post.php' ) )
		);
		print '<input type="hidden" name="action" value="">';
		print '<input type="hidden" name="_wpnonce" value="">';
		print '<input type="hidden" name="comment_id" value="">';
		print '<input type="hidden" name="trolltrap" value="">';
		printf( '<input type="hidden" name="paged" value="%d">', (int) $paged );
		printf( '<input type="hidden" name="p" value="%d">', (int) $p );
		if ( '' !== $comment_status ) {
			printf( '<input type="hidden" name="comment_status" value="%s">', esc_attr( $comment_status ) );
		}
		if ( '' !== $trolltrap_status ) {
			printf( '<input type="hidden" name="trolltrap_status" value="%s">', esc_attr( $trolltrap_status ) );
		}
		print '</form>';

		$trapped_label = wp_json_encode( __( 'Trapped', 'troll-trap' ) );
		$saving_label  = wp_json_encode( __( 'Saving...', 'troll-trap' ) );
		$error_label   = wp_json_encode( __( 'Update failed.', 'troll-trap' ) );

		print '<script>';
		print '(function(){';
		print 'var f=document.getElementById("trolltrap-comment-action-form");';
		print 'var trappedLabel=' . $trapped_label . ';'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded translated string.
		print 'var savingLabel=' . $saving_label . ';'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded translated string.
		print 'var errorLabel=' . $error_label . ';'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded translated string.
		print 'function updateRowUi(wrap,trapped,msg,filterVal){';
		print 'var sel=wrap?wrap.querySelector(".trolltrap-filter-select"):null;';
		print 'var badge=wrap?wrap.querySelector(".trolltrap-status-badge"):null;';
		print 'var status=wrap?wrap.querySelector(".trolltrap-ajax-status"):null;';
		print 'if(sel&&filterVal){sel.value=filterVal;}';
		print 'if(sel){sel.style.border=trapped?"1px solid #d63638":"";}';
		print 'if(badge){badge.textContent=trapped?trappedLabel:"";badge.style.display=trapped?"inline-block":"none";}';
		print 'if(status&&msg){status.textContent=msg;}';
		print '}';
		print 'document.addEventListener("click",function(e){';
		print 'var applyBtn=e.target&&e.target.closest?e.target.closest(".trolltrap-apply-filter"):null;';
		print 'if(applyBtn){';
		print 'e.preventDefault();';
		print 'var wrap=applyBtn.closest(".trolltrap-column-controls");';
		print 'var sel=wrap?wrap.querySelector(".trolltrap-filter-select"):null;';
		print 'if(!sel){return;}';
		print 'var cid=applyBtn.getAttribute("data-comment-id")||"";';
		print 'var nonce=applyBtn.getAttribute("data-nonce")||"";';
		print 'var val=sel.value;';
		print 'if(typeof window.fetch==="function"&&typeof window.ajaxurl==="string"){';
		print 'var status=wrap?wrap.querySelector(".trolltrap-ajax-status"):null;';
		print 'if(status){status.textContent=savingLabel;}';
		print 'applyBtn.disabled=true;';
		print 'var body=new URLSearchParams({action:"trolltrap_set_filter",_wpnonce:nonce,comment_id:cid,trolltrap:val});';
		print 'fetch(window.ajaxurl,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded; charset=UTF-8"},body:body.toString()})';
		print '.then(function(r){return r.json();})';
		print '.then(function(res){';
		print 'applyBtn.disabled=false;';
		print 'if(res&&res.success&&res.data){updateRowUi(wrap,!!res.data.trapped,res.data.message||"",res.data.filter);}';
		print 'else if(status){status.textContent=(res&&res.data&&res.data.message)?res.data.message:errorLabel;}';
		print '}).catch(function(){applyBtn.disabled=false;if(status){status.textContent=errorLabel;}});';
		print 'return;';
		print '}';
		print 'if(f){f.elements.action.value="trolltrap_set_filter";f.elements._wpnonce.value=nonce;f.elements.comment_id.value=cid;f.elements.trolltrap.value=val;f.submit();}';
		print 'return;';
		print '}';
		print 'var glBtn=e.target&&e.target.closest?e.target.closest(".trolltrap-graylist-author"):null;';
		print 'if(glBtn){';
		print 'e.preventDefault();';
		print 'if(typeof window.fetch!=="function"||typeof window.ajaxurl!=="string"){return;}';
		print 'var wrap2=glBtn.closest(".trolltrap-column-controls");';
		print 'var status2=wrap2?wrap2.querySelector(".trolltrap-ajax-status"):null;';
		print 'if(status2){status2.textContent=savingLabel;}';
		print 'glBtn.disabled=true;';
		print 'var body2=new URLSearchParams({action:"trolltrap_graylist_author",_wpnonce:glBtn.getAttribute("data-nonce")||"",comment_id:glBtn.getAttribute("data-comment-id")||""});';
		print 'fetch(window.ajaxurl,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded; charset=UTF-8"},body:body2.toString()})';
		print '.then(function(r){return r.json();})';
		print '.then(function(res){';
		print 'if(res&&res.success&&res.data){updateRowUi(wrap2,true,res.data.message||"",res.data.filter);glBtn.style.display="none";}';
		print 'else{glBtn.disabled=false;if(status2){status2.textContent=(res&&res.data&&res.data.message)?res.data.message:errorLabel;}}';
		print '}).catch(function(){glBtn.disabled=false;if(status2){status2.textContent=errorLabel;}});';
		print 'return;';
		print '}';
		print 'var b=e.target&&e.target.closest?e.target.closest(".trolltrap-regenerate-ai"):null;';
		print 'if(b&&f){';
		print 'e.preventDefault();';
		print 'f.elements.action.value="trolltrap_regenerate_ai";';
		print 'f.elements._wpnonce.value=b.getAttribute("data-nonce")||"";';
		print 'f.elements.comment_id.value=b.getAttribute("data-comment-id")||"";';
		print 'f.elements.trolltrap.value="";';
		print 'f.submit();';
		print '}';
		print '});';
		print '})();';
		print '</script>';
	}


	/**
	 * Resolve the configured default filter, falling back to the first enabled
	 * assignable filter if the configured default has been disabled.
	 *
	 * @return string
	 */
	private function resolve_default_assignable_filter() {

		$default_filter = (string) get_option( 'trolltrap_default_filter', 'piglatin' );
		$assignable     = array_keys( $this->filters->assignable() );

		if ( in_array( $default_filter, $assignable, true ) ) {
			return $default_filter;
		}

		if ( ! empty( $assignable ) ) {
			return $assignable[0];
		}

		return 'piglatin';
	}


	/**
	 * Pick the best author identifier (email first, falling back to IP) for
	 * 1-click "Graylist author" triage.
	 *
	 * @param WP_Comment $comment Comment object.
	 * @return string Lowercased email or IP, or empty string if neither exists.
	 */
	public function graylist_token_for_comment( $comment ) {

		if ( ! $comment ) {
			return '';
		}

		$email = strtolower( trim( (string) $comment->comment_author_email ) );
		if ( '' !== $email ) {
			return $email;
		}

		return trim( (string) $comment->comment_author_IP );
	}


	/**
	 * Apply a chosen filter slug to a comment, clearing stale allowlist/retry
	 * state and notifying caches.
	 *
	 * @param int    $comment_id Comment ID.
	 * @param string $raw_filter Raw filter slug.
	 * @return string The normalized filter slug that was saved.
	 */
	public function apply_filter_to_comment( $comment_id, $raw_filter ) {

		$comment_id = absint( $comment_id );
		$allowed    = $this->filters->slugs();
		$raw        = sanitize_key( (string) $raw_filter );
		$filter     = in_array( $raw, $allowed, true ) ? $raw : 'none';
		$previous   = (string) get_comment_meta( $comment_id, '_trolltrap_filter', true );

		// Switching onto 'llm' from another filter gives a fresh retry budget.
		if ( 'llm' === $filter && 'llm' !== $previous ) {
			delete_comment_meta( $comment_id, '_trolltrap_llm_attempts' );
		}

		update_comment_meta( $comment_id, '_trolltrap_filter', $filter );

		// Manually applying a trap filter supersedes any prior allowlist badge.
		if ( 'none' !== $filter ) {
			delete_comment_meta( $comment_id, '_trolltrap_allowed' );
		}

		Mahangu_Troll_Trap::notify_filter_changed( $comment_id, $filter );

		return $filter;
	}


	/**
	 * Append a comment's author email (or IP fallback) to the graylist and trap
	 * the comment immediately with the default assignable filter.
	 *
	 * @param int $comment_id Comment ID.
	 * @return array{token:string,filter:string,added:bool}|WP_Error
	 */
	public function graylist_author_for_comment( $comment_id ) {

		$comment_id = absint( $comment_id );
		$comment    = $comment_id ? get_comment( $comment_id ) : null;

		if ( ! $comment ) {
			return new WP_Error( 'invalid_comment', __( 'Invalid comment.', 'troll-trap' ) );
		}

		if ( ! empty( $comment->user_id ) && user_can( (int) $comment->user_id, 'moderate_comments' ) ) {
			return new WP_Error( 'moderator_exempt', __( 'Moderators cannot be graylisted.', 'troll-trap' ) );
		}

		$token = $this->graylist_token_for_comment( $comment );
		if ( '' === $token ) {
			return new WP_Error( 'no_author_token', __( 'This comment has no author email or IP address to graylist.', 'troll-trap' ) );
		}

		$existing_raw   = (string) get_option( 'trolltrap_words', '' );
		$existing_lines = preg_split( '/\r\n|\r|\n/', $existing_raw );
		$lower_lines    = array();

		if ( is_array( $existing_lines ) ) {
			foreach ( $existing_lines as $line ) {
				$trimmed = trim( $line );
				if ( '' !== $trimmed ) {
					$lower_lines[] = strtolower( $trimmed );
				}
			}
		}

		$added = false;
		if ( ! in_array( strtolower( $token ), $lower_lines, true ) ) {
			$updated = '' === trim( $existing_raw ) ? $token : rtrim( $existing_raw ) . "\n" . $token;
			update_option( 'trolltrap_words', sanitize_textarea_field( $updated ) );
			$added = true;
		}

		$default_filter = $this->resolve_default_assignable_filter();
		$filter         = $this->apply_filter_to_comment( $comment_id, $default_filter );

		return array(
			'token'  => $token,
			'filter' => $filter,
			'added'  => $added,
		);
	}


	/**
	 * AJAX handler for in-place per-comment filter updates from edit-comments.php.
	 */
	public function ajax_set_filter() {

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $method ) {
			wp_send_json_error( array( 'message' => __( 'POST is required.', 'troll-trap' ) ), 405 );
		}

		if ( ! current_user_can( 'moderate_comments' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'troll-trap' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately below with check_ajax_referer() bound to this comment ID.
		$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
		if ( ! $comment_id || ! get_comment( $comment_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid comment.', 'troll-trap' ) ), 400 );
		}

		check_ajax_referer( 'trolltrap_set_filter_' . $comment_id, '_wpnonce' );

		$raw    = isset( $_POST['trolltrap'] ) ? sanitize_key( wp_unslash( $_POST['trolltrap'] ) ) : '';
		$filter = $this->apply_filter_to_comment( $comment_id, $raw );

		wp_send_json_success(
			array(
				'comment_id' => $comment_id,
				'filter'     => $filter,
				'trapped'    => ( 'none' !== $filter ),
				'message'    => __( 'Saved.', 'troll-trap' ),
			)
		);
	}


	/**
	 * AJAX handler for 1-click "Graylist author" triage on edit-comments.php.
	 */
	public function ajax_graylist_author() {

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $method ) {
			wp_send_json_error( array( 'message' => __( 'POST is required.', 'troll-trap' ) ), 405 );
		}

		if ( ! current_user_can( 'moderate_comments' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'troll-trap' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately below with check_ajax_referer() bound to this comment ID.
		$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
		if ( ! $comment_id || ! get_comment( $comment_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid comment.', 'troll-trap' ) ), 400 );
		}

		check_ajax_referer( 'trolltrap_graylist_author_' . $comment_id, '_wpnonce' );

		$result = $this->graylist_author_for_comment( $comment_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'comment_id' => $comment_id,
				'token'      => $result['token'],
				'filter'     => $result['filter'],
				'message'    => sprintf(
					/* translators: %s: graylisted email address or IP. */
					__( 'Graylisted %s.', 'troll-trap' ),
					$result['token']
				),
			)
		);
	}


	/**
	 * Handler for the admin-post.php endpoint that updates the per-comment
	 * filter (fallback path when JS/fetch is unavailable).
	 */
	public function handle_set_filter() {

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'POST is required.', 'troll-trap' ), 405 );
		}

		if ( ! current_user_can( 'moderate_comments' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'troll-trap' ), 403 );
		}

		$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
		if ( ! $comment_id || ! get_comment( $comment_id ) ) {
			wp_die( esc_html__( 'Invalid comment.', 'troll-trap' ), 400 );
		}

		check_admin_referer( 'trolltrap_set_filter_' . $comment_id );

		$raw = isset( $_POST['trolltrap'] ) ? sanitize_key( wp_unslash( $_POST['trolltrap'] ) ) : '';
		$this->apply_filter_to_comment( $comment_id, $raw );

		wp_safe_redirect( $this->comments_redirect_url() );
		exit;
	}


	/**
	 * Handler for the per-comment "Regenerate AI rewrite" button. Drops the
	 * cached rewrite for one comment and re-queues the wp-cron job so a fresh
	 * one is requested on the next cron tick.
	 *
	 * Useful when an admin gets a poor or off-style rewrite and wants another
	 * shot without touching the comment or the AI settings.
	 */
	public function handle_regenerate_ai() {

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'POST is required.', 'troll-trap' ), 405 );
		}

		if ( ! current_user_can( 'moderate_comments' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'troll-trap' ), 403 );
		}

		$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
		if ( ! $comment_id || ! get_comment( $comment_id ) ) {
			wp_die( esc_html__( 'Invalid comment.', 'troll-trap' ), 400 );
		}

		check_admin_referer( 'trolltrap_regenerate_ai_' . $comment_id );

		$tt = mahangu_troll_trap();
		if ( $tt && $tt->ai ) {
			$tt->ai->regenerate( $comment_id );
		} else {
			delete_comment_meta( $comment_id, '_trolltrap_llm_text' );
		}

		wp_safe_redirect( $this->comments_redirect_url() );
		exit;
	}


	/**
	 * Build the edit-comments.php redirect URL preserving pagination, post
	 * filter, comment_status, and trolltrap_status from the POST submission.
	 *
	 * Callers verify the admin nonce before invoking this helper.
	 *
	 * @return string
	 */
	private function comments_redirect_url() {

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Caller verified the admin nonce before calling this helper.
		$redirect         = admin_url( 'edit-comments.php' );
		$paged            = isset( $_POST['paged'] ) ? absint( $_POST['paged'] ) : 0;
		$p                = isset( $_POST['p'] ) ? absint( $_POST['p'] ) : 0;
		$comment_status   = isset( $_POST['comment_status'] ) ? sanitize_key( wp_unslash( $_POST['comment_status'] ) ) : '';
		$trolltrap_status = isset( $_POST['trolltrap_status'] ) ? sanitize_key( wp_unslash( $_POST['trolltrap_status'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $paged ) {
			$redirect = add_query_arg( 'paged', $paged, $redirect );
		}
		if ( $p ) {
			$redirect = add_query_arg( 'p', $p, $redirect );
		}
		if ( '' !== $comment_status ) {
			$redirect = add_query_arg( 'comment_status', $comment_status, $redirect );
		}
		if ( '' !== $trolltrap_status ) {
			$redirect = add_query_arg( 'trolltrap_status', $trolltrap_status, $redirect );
		}

		return $redirect;
	}
}
