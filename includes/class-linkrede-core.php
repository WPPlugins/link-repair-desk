<?php
/**
 * Core logic for Link Repair Desk: tables, scanner, checker, fixer, tickets.
 *
 * @package LinkRepairDesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LinkRede_Core {

	const OPTION_SETTINGS = 'linkrede_settings';
	const OPTION_QUEUE    = 'linkrede_scan_queue';

	/* ------------------------------------------------------------------ */
	/* Lifecycle                                                           */
	/* ------------------------------------------------------------------ */

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedule' ) );
		if ( ! wp_next_scheduled( LINKREDE_CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'linkrede_every_five_minutes', LINKREDE_CRON_HOOK );
		}
	}

	public static function add_cron_schedule( $schedules ) {
		if ( ! isset( $schedules['linkrede_every_five_minutes'] ) ) {
			$schedules['linkrede_every_five_minutes'] = array(
				'interval' => 300,
				'display'  => __( 'Every five minutes (Link Repair Desk)', 'link-repair-desk' ),
			);
		}
		return $schedules;
	}

	public static function activate() {
		self::create_tables();
		if ( false === get_option( self::OPTION_SETTINGS ) ) {
			add_option( self::OPTION_SETTINGS, self::default_settings() );
		}
		if ( false === get_option( self::OPTION_QUEUE ) ) {
			add_option( self::OPTION_QUEUE, array(), '', false );
		}
	}

	public static function deactivate() {
		$timestamp = wp_next_scheduled( LINKREDE_CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, LINKREDE_CRON_HOOK );
		}
	}

	public static function default_settings() {
		return array(
			'posts_per_batch'  => 3,
			'checks_per_batch' => 10,
			'post_types'       => array( 'post', 'page' ),
		);
	}

	public static function settings() {
		$saved = get_option( self::OPTION_SETTINGS, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::default_settings(), $saved );
	}

	public static function links_table() {
		global $wpdb;
		return $wpdb->prefix . 'linkrede_links';
	}

	public static function tickets_table() {
		global $wpdb;
		return $wpdb->prefix . 'linkrede_tickets';
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$links   = self::links_table();
		$tickets = self::tickets_table();

		$sql_links = "CREATE TABLE $links (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			url VARCHAR(2083) NOT NULL,
			url_hash CHAR(32) NOT NULL,
			anchor VARCHAR(255) NOT NULL DEFAULT '',
			is_internal TINYINT(1) NOT NULL DEFAULT 0,
			check_status VARCHAR(20) NOT NULL DEFAULT 'pending',
			http_code SMALLINT NULL,
			error_class VARCHAR(60) NOT NULL DEFAULT '',
			wayback_url VARCHAR(2083) NOT NULL DEFAULT '',
			repair_status VARCHAR(20) NOT NULL DEFAULT 'none',
			before_url VARCHAR(2083) NOT NULL DEFAULT '',
			after_url VARCHAR(2083) NOT NULL DEFAULT '',
			checked_at DATETIME NULL,
			fixed_at DATETIME NULL,
			verified_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY post_url (post_id, url_hash),
			KEY check_status (check_status),
			KEY repair_status (repair_status)
		) $charset;";

		$sql_tickets = "CREATE TABLE $tickets (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			state VARCHAR(20) NOT NULL DEFAULT 'open',
			manual_state VARCHAR(20) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY post_id (post_id)
		) $charset;";

		dbDelta( $sql_links );
		dbDelta( $sql_tickets );
	}

	/* ------------------------------------------------------------------ */
	/* Scanning                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Build the scan queue from all published posts of the configured types.
	 *
	 * @return int Number of posts queued.
	 */
	public static function build_queue() {
		$settings = self::settings();
		$types    = (array) $settings['post_types'];
		$ids      = get_posts(
			array(
				'post_type'      => $types,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		update_option( self::OPTION_QUEUE, array_map( 'intval', $ids ), false );
		return count( $ids );
	}

	public static function queue_remaining() {
		$queue = get_option( self::OPTION_QUEUE, array() );
		return is_array( $queue ) ? count( $queue ) : 0;
	}

	public static function run_scheduled_scan() {
		self::process_batch();
	}

	/**
	 * Process one batch: extract links from queued posts, then check a
	 * bounded number of pending links. Safe to call from cron or admin.
	 *
	 * @return array Summary counts: posts_scanned, links_found, links_checked.
	 */
	public static function process_batch() {
		$settings       = self::settings();
		$posts_per      = max( 1, (int) $settings['posts_per_batch'] );
		$checks_per     = max( 1, (int) $settings['checks_per_batch'] );
		$queue          = get_option( self::OPTION_QUEUE, array() );
		if ( ! is_array( $queue ) ) {
			$queue = array();
		}
		$summary = array(
			'posts_scanned' => 0,
			'links_found'   => 0,
			'links_checked' => 0,
		);

		$batch = array_splice( $queue, 0, $posts_per );
		foreach ( $batch as $post_id ) {
			$found = self::extract_links_for_post( (int) $post_id );
			$summary['posts_scanned']++;
			$summary['links_found'] += $found;
		}
		update_option( self::OPTION_QUEUE, $queue, false );

		global $wpdb;
		$table   = self::links_table();
		$pending = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM $table WHERE check_status = %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'pending',
				$checks_per
			)
		);
		if ( $pending ) {
			foreach ( $pending as $row ) {
				self::check_link_row( $row );
				$summary['links_checked']++;
			}
		}
		return $summary;
	}

	/**
	 * Extract <a href> links from a post's content and upsert link rows.
	 *
	 * @param int $post_id Post ID.
	 * @return int Number of distinct links found in the content.
	 */
	public static function extract_links_for_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return 0;
		}
		$content = $post->post_content;
		$found   = array();
		if ( preg_match_all( '/<a\s[^>]*href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$raw = html_entity_decode( trim( $m[2] ), ENT_QUOTES, 'UTF-8' );
				if ( '' === $raw ) {
					continue;
				}
				$lower = strtolower( $raw );
				if ( 0 === strpos( $lower, '#' ) || 0 === strpos( $lower, 'mailto:' ) || 0 === strpos( $lower, 'tel:' ) || 0 === strpos( $lower, 'javascript:' ) || 0 === strpos( $lower, 'data:' ) ) {
					continue;
				}
				$url = self::resolve_url( $raw, $post_id );
				if ( '' === $url ) {
					continue;
				}
				$anchor           = trim( wp_strip_all_tags( $m[3] ) );
				$found[ md5( $url ) ] = array(
					'url'    => $url,
					'anchor' => substr( $anchor, 0, 255 ),
				);
			}
		}

		global $wpdb;
		$table     = self::links_table();
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$now       = current_time( 'mysql' );
		foreach ( $found as $hash => $data ) {
			$host       = wp_parse_url( $data['url'], PHP_URL_HOST );
			$is_int     = ( $host && $site_host && strtolower( $host ) === strtolower( $site_host ) ) ? 1 : 0;
			$existing   = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT id FROM $table WHERE post_id = %d AND url_hash = %s ORDER BY id ASC", $post_id, $hash ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			if ( $existing ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$table,
					array(
						'anchor'      => $data['anchor'],
						'is_internal' => $is_int,
						'updated_at'  => $now,
					),
					array( 'id' => (int) $existing ),
					array( '%s', '%d', '%s' ),
					array( '%d' )
				);
			} else {
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$table,
					array(
						'post_id'      => $post_id,
						'url'          => $data['url'],
						'url_hash'     => $hash,
						'anchor'       => $data['anchor'],
						'is_internal'  => $is_int,
						'check_status' => 'pending',
						'created_at'   => $now,
						'updated_at'   => $now,
					),
					array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
				);
			}
		}

		// Drop rows for links that vanished from the content, unless they
		// carry repair history (kept for the repair-proof report).
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT id, url_hash, repair_status FROM $table WHERE post_id = %d", $post_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( $rows ) {
			foreach ( $rows as $row ) {
				if ( ! isset( $found[ $row->url_hash ] ) && 'none' === $row->repair_status ) {
					$wpdb->delete( $table, array( 'id' => (int) $row->id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		}
		self::recompute_ticket( $post_id );
		return count( $found );
	}

	public static function resolve_url( $raw, $post_id ) {
		if ( 0 === strpos( $raw, '//' ) ) {
			$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
			$raw    = $scheme . ':' . $raw;
		} elseif ( 0 === strpos( $raw, '/' ) ) {
			$raw = home_url( $raw );
		} elseif ( ! preg_match( '#^https?://#i', $raw ) ) {
			// Relative to the post permalink directory.
			$base = get_permalink( $post_id );
			if ( $base ) {
				$dir = substr( $base, 0, strrpos( $base, '/' ) + 1 );
				$raw = $dir . $raw;
			}
		}
		$url = esc_url_raw( $raw );
		if ( '' === $url ) {
			return '';
		}
		// Strip fragment: fragments are never sent to the server.
		$pos = strpos( $url, '#' );
		if ( false !== $pos ) {
			$url = substr( $url, 0, $pos );
		}
		return $url;
	}

	/* ------------------------------------------------------------------ */
	/* Checking                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Perform an HTTP check for one URL.
	 *
	 * @param string $url URL to check.
	 * @return array {status: ok|broken|error, http_code: int|null, error_class: string}
	 */
	public static function check_url( $url ) {
		$args = array(
			'timeout'     => 8,
			'redirection' => 5,
			'user-agent'  => 'Link Repair Desk/' . LINKREDE_VERSION . '; ' . home_url( '/' ),
		);
		$response = wp_remote_head( $url, $args );
		if ( is_wp_error( $response ) ) {
			// Some servers refuse HEAD at the transport level; try a small GET.
			$get_args             = $args;
			$get_args['headers']  = array( 'Range' => 'bytes=0-1023' );
			$response             = wp_remote_get( $url, $get_args );
			if ( is_wp_error( $response ) ) {
				return array(
					'status'      => 'error',
					'http_code'   => null,
					'error_class' => $response->get_error_code(),
				);
			}
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 405 === $code || 501 === $code ) {
			$get_args            = $args;
			$get_args['headers'] = array( 'Range' => 'bytes=0-1023' );
			$get                 = wp_remote_get( $url, $get_args );
			if ( ! is_wp_error( $get ) ) {
				$code = (int) wp_remote_retrieve_response_code( $get );
			}
		}
		if ( $code >= 400 ) {
			return array(
				'status'      => 'broken',
				'http_code'   => $code,
				'error_class' => 'http_' . $code,
			);
		}
		if ( $code > 0 ) {
			return array(
				'status'      => 'ok',
				'http_code'   => $code,
				'error_class' => '',
			);
		}
		return array(
			'status'      => 'error',
			'http_code'   => null,
			'error_class' => 'no_response',
		);
	}

	/**
	 * Check one stored link row and, for broken external links, look up a
	 * Wayback Machine snapshot candidate.
	 *
	 * @param object $row Row from the links table.
	 * @return array Check result (see check_url).
	 */
	public static function check_link_row( $row ) {
		global $wpdb;
		$table  = self::links_table();
		$result = self::check_url( $row->url );
		$data   = array(
			'check_status' => $result['status'],
			'http_code'    => $result['http_code'],
			'error_class'  => $result['error_class'],
			'checked_at'   => current_time( 'mysql' ),
			'updated_at'   => current_time( 'mysql' ),
		);
		if ( 'broken' === $result['status'] || 'error' === $result['status'] ) {
			if ( empty( $row->wayback_url ) && ! $row->is_internal ) {
				$snapshot = self::wayback_lookup( $row->url );
				if ( '' !== $snapshot ) {
					$data['wayback_url'] = $snapshot;
				}
			}
		}
		$wpdb->update( $table, $data, array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::recompute_ticket( (int) $row->post_id );
		return $result;
	}

	/**
	 * Ask the Wayback Machine availability API for the closest snapshot.
	 *
	 * @param string $url Original URL.
	 * @return string Snapshot URL or '' when none is available.
	 */
	public static function wayback_lookup( $url ) {
		$api      = 'https://archive.org/wayback/available?url=' . rawurlencode( $url );
		$response = wp_remote_get(
			$api,
			array(
				'timeout'    => 8,
				'user-agent' => 'Link Repair Desk/' . LINKREDE_VERSION . '; ' . home_url( '/' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['archived_snapshots']['closest']['available'] ) ) {
			return '';
		}
		$snapshot = isset( $body['archived_snapshots']['closest']['url'] ) ? $body['archived_snapshots']['closest']['url'] : '';
		return esc_url_raw( $snapshot );
	}

	/* ------------------------------------------------------------------ */
	/* Fixing                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Replace a link's URL inside its post content, record before/after,
	 * and re-check the new target. The ticket only reaches fixed-verified
	 * when the re-check passes.
	 *
	 * @param int    $link_id Link row ID.
	 * @param string $new_url Replacement URL (unvalidated).
	 * @return true|WP_Error
	 */
	public static function replace_link( $link_id, $new_url ) {
		global $wpdb;
		$table = self::links_table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $link_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( ! $row ) {
			return new WP_Error( 'linkrede_no_link', __( 'Link record not found.', 'link-repair-desk' ) );
		}
		if ( ! current_user_can( 'edit_post', (int) $row->post_id ) ) {
			return new WP_Error( 'linkrede_forbidden', __( 'You are not allowed to edit this post.', 'link-repair-desk' ) );
		}
		$new_url = esc_url_raw( trim( (string) $new_url ) );
		// Validate shape only (scheme + host). Deliberately NOT
		// wp_http_validate_url(): it depends on live DNS resolution and
		// rejects otherwise fine URLs when DNS hiccups. A dead or
		// unreachable target is caught by the mandatory re-check below
		// and never closes the ticket — that is the safety net by design.
		$parsed  = wp_parse_url( $new_url );
		if ( '' === $new_url || ! $parsed || empty( $parsed['host'] ) || ! isset( $parsed['scheme'] ) || ! in_array( strtolower( $parsed['scheme'] ), array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'linkrede_bad_url', __( 'The replacement URL is not valid.', 'link-repair-desk' ) );
		}
		$post = get_post( (int) $row->post_id );
		if ( ! $post ) {
			return new WP_Error( 'linkrede_no_post', __( 'Post not found.', 'link-repair-desk' ) );
		}
		$old_url = $row->url;
		if ( $new_url === $old_url ) {
			return new WP_Error( 'linkrede_same_url', __( 'The replacement URL is the same as the current URL.', 'link-repair-desk' ) );
		}
		$content = $post->post_content;
		// The content may hold the URL in several forms: absolute,
		// &-encoded, or (for internal links) root-relative. Try each.
		$candidates = array(
			array( $old_url, $new_url ),
			array( str_replace( '&', '&amp;', $old_url ), str_replace( '&', '&amp;', $new_url ) ),
		);
		if ( $row->is_internal ) {
			$relative_old = wp_make_link_relative( $old_url );
			$relative_new = wp_make_link_relative( $new_url );
			if ( $relative_old && $relative_old !== $old_url ) {
				$candidates[] = array( $relative_old, $relative_new ? $relative_new : $new_url );
			}
		}
		$new_content = $content;
		foreach ( $candidates as $pair ) {
			$attempt = str_replace( $pair[0], $pair[1], $content );
			if ( $attempt !== $content ) {
				$new_content = $attempt;
				break;
			}
		}
		if ( $new_content === $content ) {
			return new WP_Error( 'linkrede_not_in_content', __( 'The URL was not found in the post content, so nothing was changed.', 'link-repair-desk' ) );
		}
		$updated = wp_update_post(
			array(
				'ID'           => (int) $post->ID,
				'post_content' => $new_content,
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$now = current_time( 'mysql' );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'before_url'    => $old_url,
				'after_url'     => $new_url,
				'url'           => $new_url,
				'url_hash'      => md5( $new_url ),
				'fixed_at'      => $now,
				'repair_status' => 'none',
				'updated_at'    => $now,
			),
			array( 'id' => (int) $row->id )
		);

		// Confirm the record actually moved to the new URL before the
		// re-check; never mark a repair verified on a stale record.
		$fresh = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $link_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( ! $fresh || $fresh->url !== $new_url ) {
			return new WP_Error( 'linkrede_update_failed', __( 'The repair record could not be updated, so the fix was not marked as done.', 'link-repair-desk' ) );
		}
		// Re-check the replacement target right away.
		$result = self::check_url( $new_url );
		$data   = array(
			'check_status' => $result['status'],
			'http_code'    => $result['http_code'],
			'error_class'  => $result['error_class'],
			'checked_at'   => current_time( 'mysql' ),
			'updated_at'   => current_time( 'mysql' ),
		);
		if ( 'ok' === $result['status'] ) {
			$data['repair_status'] = 'replaced_verified';
			$data['verified_at']   = current_time( 'mysql' );
		} else {
			$data['repair_status'] = 'replace_failed';
		}
		$wpdb->update( $table, $data, array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::recompute_ticket( (int) $row->post_id );
		return true;
	}

	public static function set_link_ignored( $link_id, $ignored ) {
		global $wpdb;
		$table = self::links_table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $link_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( ! $row ) {
			return new WP_Error( 'linkrede_no_link', __( 'Link record not found.', 'link-repair-desk' ) );
		}
		if ( ! current_user_can( 'edit_post', (int) $row->post_id ) ) {
			return new WP_Error( 'linkrede_forbidden', __( 'You are not allowed to edit this post.', 'link-repair-desk' ) );
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'repair_status' => $ignored ? 'ignored' : 'none',
				'updated_at'    => current_time( 'mysql' ),
			),
			array( 'id' => (int) $row->id )
		);
		self::recompute_ticket( (int) $row->post_id );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Tickets                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Recompute a post's repair ticket from its link rows.
	 *
	 * Effective state:
	 *  - fixed_verified: no open problems remain and at least one link was
	 *    replaced and verified.
	 *  - ignored: every open problem is marked ignored (or manual override).
	 *  - in_progress: repair work has started but problems remain.
	 *  - open: problems exist and no repair work has started.
	 * Posts with no problems and no repairs get no ticket row.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function recompute_ticket( $post_id ) {
		global $wpdb;
		$links_table   = self::links_table();
		$tickets_table = self::tickets_table();
		$rows          = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT check_status, repair_status FROM $links_table WHERE post_id = %d", $post_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$problems        = 0;
		$problems_open   = 0;
		$repaired        = 0;
		$any_repair_work = false;
		if ( $rows ) {
			foreach ( $rows as $r ) {
				$is_problem = ( 'broken' === $r->check_status || 'error' === $r->check_status || 'replace_failed' === $r->repair_status );
				if ( 'replaced_verified' === $r->repair_status ) {
					$repaired++;
					$any_repair_work = true;
				}
				if ( 'replace_failed' === $r->repair_status || ! empty( $r->repair_status ) && 'none' !== $r->repair_status ) {
					$any_repair_work = true;
				}
				if ( $is_problem ) {
					$problems++;
					if ( 'ignored' !== $r->repair_status ) {
						$problems_open++;
					}
				}
			}
		}
		$now      = current_time( 'mysql' );
		$existing = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM $tickets_table WHERE post_id = %d", $post_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( 0 === $problems && 0 === $repaired ) {
			if ( $existing ) {
				$wpdb->delete( $tickets_table, array( 'post_id' => $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return;
		}

		if ( 0 === $problems_open && $repaired > 0 ) {
			$computed = 'fixed_verified';
		} elseif ( 0 === $problems_open && $problems > 0 ) {
			$computed = 'ignored';
		} elseif ( $any_repair_work ) {
			$computed = 'in_progress';
		} else {
			$computed = 'open';
		}

		$manual = $existing ? $existing->manual_state : '';
		$state  = $computed;
		if ( '' !== $manual && 'fixed_verified' !== $computed ) {
			$state = $manual;
		}
		if ( $existing ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$tickets_table,
				array(
					'state'      => $state,
					'updated_at' => $now,
				),
				array( 'id' => (int) $existing->id )
			);
		} else {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$tickets_table,
				array(
					'post_id'    => $post_id,
					'state'      => $state,
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%d', '%s', '%s', '%s' )
			);
		}
	}

	public static function set_ticket_manual_state( $ticket_id, $manual_state ) {
		global $wpdb;
		$tickets_table = self::tickets_table();
		$ticket        = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM $tickets_table WHERE id = %d", $ticket_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( ! $ticket ) {
			return new WP_Error( 'linkrede_no_ticket', __( 'Ticket not found.', 'link-repair-desk' ) );
		}
		if ( ! current_user_can( 'edit_post', (int) $ticket->post_id ) ) {
			return new WP_Error( 'linkrede_forbidden', __( 'You are not allowed to edit this post.', 'link-repair-desk' ) );
		}
		$allowed = array( '', 'in_progress', 'ignored' );
		if ( ! in_array( $manual_state, $allowed, true ) ) {
			return new WP_Error( 'linkrede_bad_state', __( 'Invalid ticket state.', 'link-repair-desk' ) );
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$tickets_table,
			array(
				'manual_state' => $manual_state,
				'updated_at'   => current_time( 'mysql' ),
			),
			array( 'id' => (int) $ticket_id )
		);
		self::recompute_ticket( (int) $ticket->post_id );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Report data                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Rows for the repair-proof report: every link that was found broken or
	 * went through a repair, with before/after and verification data.
	 *
	 * @return array List of row objects with post_title joined in PHP.
	 */
	public static function report_rows() {
		global $wpdb;
		$table = self::links_table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT * FROM $table WHERE check_status IN ('broken','error') OR repair_status IN ('replaced_verified','replace_failed') OR before_url <> '' ORDER BY post_id ASC, id ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( ! $rows ) {
			return array();
		}
		foreach ( $rows as $row ) {
			$post              = get_post( (int) $row->post_id );
			$row->post_title   = $post ? $post->post_title : '(deleted post)';
			$row->ticket_state = '';
			$ticket            = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( 'SELECT state FROM ' . self::tickets_table() . ' WHERE post_id = %d', (int) $row->post_id )
			);
			if ( $ticket ) {
				$row->ticket_state = $ticket->state;
			}
		}
		return $rows;
	}

	public static function state_label( $state ) {
		$labels = array(
			'open'           => __( 'Open', 'link-repair-desk' ),
			'in_progress'    => __( 'In progress', 'link-repair-desk' ),
			'fixed_verified' => __( 'Fixed & verified', 'link-repair-desk' ),
			'ignored'        => __( 'Ignored', 'link-repair-desk' ),
		);
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}
}
