<?php
/**
 * Admin UI for Link Repair Desk: tickets, report, settings, actions.
 *
 * @package LinkRepairDesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LinkRede_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_linkrede_start_scan', array( __CLASS__, 'handle_start_scan' ) );
		add_action( 'admin_post_linkrede_run_batch', array( __CLASS__, 'handle_run_batch' ) );
		add_action( 'admin_post_linkrede_replace_link', array( __CLASS__, 'handle_replace_link' ) );
		add_action( 'admin_post_linkrede_ignore_link', array( __CLASS__, 'handle_ignore_link' ) );
		add_action( 'admin_post_linkrede_ticket_state', array( __CLASS__, 'handle_ticket_state' ) );
		add_action( 'admin_post_linkrede_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_linkrede_export_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'admin_post_linkrede_report_print', array( __CLASS__, 'handle_report_print' ) );
	}

	public static function menu() {
		add_menu_page(
			__( 'Link Repair Desk', 'link-repair-desk' ),
			__( 'Link Repair', 'link-repair-desk' ),
			'edit_posts',
			'linkrede-tickets',
			array( __CLASS__, 'render_tickets' ),
			'dashicons-editor-unlink',
			58
		);
		add_submenu_page(
			'linkrede-tickets',
			__( 'Repair Tickets', 'link-repair-desk' ),
			__( 'Repair Tickets', 'link-repair-desk' ),
			'edit_posts',
			'linkrede-tickets',
			array( __CLASS__, 'render_tickets' )
		);
		add_submenu_page(
			'linkrede-tickets',
			__( 'Repair Report', 'link-repair-desk' ),
			__( 'Repair Report', 'link-repair-desk' ),
			'manage_options',
			'linkrede-report',
			array( __CLASS__, 'render_report' )
		);
		add_submenu_page(
			'linkrede-tickets',
			__( 'Link Repair Settings', 'link-repair-desk' ),
			__( 'Settings', 'link-repair-desk' ),
			'manage_options',
			'linkrede-settings',
			array( __CLASS__, 'render_settings' )
		);
	}

	private static function redirect_with_msg( $page, $msg ) {
		$url = add_query_arg(
			array(
				'page'    => $page,
				'linkrede_msg' => $msg,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	private static function show_msg() {
		if ( ! isset( $_GET['linkrede_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$msg = sanitize_key( wp_unslash( $_GET['linkrede_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$texts = array(
			'scan_started'   => __( 'Scan started. The first batch has been processed; further batches run in the background every five minutes.', 'link-repair-desk' ),
			'batch_done'     => __( 'Batch processed.', 'link-repair-desk' ),
			'replaced_ok'    => __( 'Link replaced and the new target was verified. ', 'link-repair-desk' ),
			'replace_failed' => __( 'Link replaced, but the new target did not pass the re-check. The ticket stays open.', 'link-repair-desk' ),
			'ignored'        => __( 'Link marked as ignored.', 'link-repair-desk' ),
			'unignored'      => __( 'Link is no longer ignored.', 'link-repair-desk' ),
			'state_saved'    => __( 'Ticket state updated.', 'link-repair-desk' ),
			'settings_saved' => __( 'Settings saved.', 'link-repair-desk' ),
			'error'          => __( 'Something went wrong. Please check the values and try again.', 'link-repair-desk' ),
		);
		if ( isset( $texts[ $msg ] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $texts[ $msg ] ) . '</p></div>';
		}
	}

	/* ---------------------------------------------------------------- */
	/* Handlers                                                          */
	/* ---------------------------------------------------------------- */

	public static function handle_start_scan() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'link-repair-desk' ) );
		}
		check_admin_referer( 'linkrede_start_scan' );
		LinkRede_Core::build_queue();
		LinkRede_Core::process_batch();
		self::redirect_with_msg( 'linkrede-tickets', 'scan_started' );
	}

	public static function handle_run_batch() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'link-repair-desk' ) );
		}
		check_admin_referer( 'linkrede_run_batch' );
		LinkRede_Core::process_batch();
		self::redirect_with_msg( 'linkrede-tickets', 'batch_done' );
	}

	public static function handle_replace_link() {
		$link_id = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		check_admin_referer( 'linkrede_replace_link_' . $link_id );
		$new_url = isset( $_POST['new_url'] ) ? esc_url_raw( wp_unslash( $_POST['new_url'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$result  = LinkRede_Core::replace_link( $link_id, $new_url );
		if ( is_wp_error( $result ) ) {
			self::redirect_with_msg( 'linkrede-tickets', 'error' );
		}
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT repair_status FROM ' . LinkRede_Core::links_table() . ' WHERE id = %d', $link_id )
		);
		if ( $row && 'replaced_verified' === $row->repair_status ) {
			self::redirect_with_msg( 'linkrede-tickets', 'replaced_ok' );
		}
		self::redirect_with_msg( 'linkrede-tickets', 'replace_failed' );
	}

	public static function handle_ignore_link() {
		$link_id = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		check_admin_referer( 'linkrede_ignore_link_' . $link_id );
		$ignored = isset( $_POST['ignored'] ) ? (int) $_POST['ignored'] : 1;
		$result  = LinkRede_Core::set_link_ignored( $link_id, 1 === $ignored );
		if ( is_wp_error( $result ) ) {
			self::redirect_with_msg( 'linkrede-tickets', 'error' );
		}
		self::redirect_with_msg( 'linkrede-tickets', $ignored ? 'ignored' : 'unignored' );
	}

	public static function handle_ticket_state() {
		$ticket_id = isset( $_POST['ticket_id'] ) ? (int) $_POST['ticket_id'] : 0;
		check_admin_referer( 'linkrede_ticket_state_' . $ticket_id );
		$state  = isset( $_POST['manual_state'] ) ? sanitize_key( wp_unslash( $_POST['manual_state'] ) ) : '';
		$result = LinkRede_Core::set_ticket_manual_state( $ticket_id, $state );
		if ( is_wp_error( $result ) ) {
			self::redirect_with_msg( 'linkrede-tickets', 'error' );
		}
		self::redirect_with_msg( 'linkrede-tickets', 'state_saved' );
	}

	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'link-repair-desk' ) );
		}
		check_admin_referer( 'linkrede_save_settings' );
		$settings                    = LinkRede_Core::settings();
		$settings['posts_per_batch'] = isset( $_POST['posts_per_batch'] ) ? max( 1, min( 50, (int) $_POST['posts_per_batch'] ) ) : $settings['posts_per_batch'];
		$settings['checks_per_batch'] = isset( $_POST['checks_per_batch'] ) ? max( 1, min( 100, (int) $_POST['checks_per_batch'] ) ) : $settings['checks_per_batch'];
		$types = array();
		if ( isset( $_POST['post_types'] ) && is_array( $_POST['post_types'] ) ) {
			foreach ( wp_unslash( $_POST['post_types'] ) as $t ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$t = sanitize_key( $t );
				if ( post_type_exists( $t ) ) {
					$types[] = $t;
				}
			}
		}
		if ( $types ) {
			$settings['post_types'] = $types;
		}
		update_option( LinkRede_Core::OPTION_SETTINGS, $settings );
		self::redirect_with_msg( 'linkrede-settings', 'settings_saved' );
	}

	public static function handle_export_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'link-repair-desk' ) );
		}
		check_admin_referer( 'linkrede_export_csv' );
		$rows = LinkRede_Core::report_rows();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="link-repair-report-' . gmdate( 'Ymd-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Post ID', 'Post title', 'Ticket state', 'Anchor', 'URL found (before)', 'HTTP code found', 'Replacement URL (after)', 'Fixed at', 'Verified at', 'Verification result', 'Repair status' ) );
		foreach ( $rows as $row ) {
			fputcsv(
				$out,
				array(
					(int) $row->post_id,
					$row->post_title,
					$row->ticket_state,
					$row->anchor,
					'' !== $row->before_url ? $row->before_url : $row->url,
					null === $row->http_code ? '' : (int) $row->http_code,
					$row->after_url,
					$row->fixed_at,
					$row->verified_at,
					$row->verified_at ? 'verified' : '',
					$row->repair_status,
				)
			);
		}
		fclose( $out );
		exit;
	}

	public static function handle_report_print() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'link-repair-desk' ) );
		}
		check_admin_referer( 'linkrede_report_print' );
		$rows = LinkRede_Core::report_rows();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html__( 'Link Repair Report', 'link-repair-desk' ) . '</title>';
		echo '<style>body{font-family:sans-serif;margin:2em;color:#111}table{border-collapse:collapse;width:100%}th,td{border:1px solid #999;padding:4px 6px;font-size:12px;text-align:left;vertical-align:top}h1{font-size:20px}.meta{color:#555}</style></head><body>';
		echo '<h1>' . esc_html__( 'Link Repair Report', 'link-repair-desk' ) . '</h1>';
		echo '<p class="meta">' . esc_html( get_bloginfo( 'name' ) ) . ' — ' . esc_html( current_time( 'mysql' ) ) . '</p>';
		self::render_report_table( $rows );
		echo '<script>window.print();</script></body></html>';
		exit;
	}

	/* ---------------------------------------------------------------- */
	/* Pages                                                             */
	/* ---------------------------------------------------------------- */

	public static function render_tickets() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'link-repair-desk' ) );
		}
		global $wpdb;
		$tickets_table = LinkRede_Core::tickets_table();
		$links_table   = LinkRede_Core::links_table();
		echo '<div class="wrap"><h1>' . esc_html__( 'Link Repair Tickets', 'link-repair-desk' ) . '</h1>';
		self::show_msg();

		if ( current_user_can( 'manage_options' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px;">';
			echo '<input type="hidden" name="action" value="linkrede_start_scan">';
			wp_nonce_field( 'linkrede_start_scan' );
			submit_button( __( 'Start full scan', 'link-repair-desk' ), 'primary', 'submit', false );
			echo '</form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;">';
			echo '<input type="hidden" name="action" value="linkrede_run_batch">';
			wp_nonce_field( 'linkrede_run_batch' );
			submit_button( __( 'Run one scan batch now', 'link-repair-desk' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '<p>' . esc_html( sprintf( /* translators: %d: posts left in queue */ __( 'Posts waiting in the scan queue: %d. Background batches also run every five minutes.', 'link-repair-desk' ), LinkRede_Core::queue_remaining() ) ) . '</p>';
		}

		$tickets = $wpdb->get_results( "SELECT * FROM $tickets_table ORDER BY FIELD(state, 'open','in_progress','fixed_verified','ignored'), updated_at DESC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $tickets ) {
			echo '<p>' . esc_html__( 'No repair tickets yet. Run a scan to find broken links.', 'link-repair-desk' ) . '</p></div>';
			return;
		}
		foreach ( $tickets as $ticket ) {
			$post = get_post( (int) $ticket->post_id );
			if ( ! $post ) {
				continue;
			}
			echo '<div class="card" style="max-width:none;margin-top:16px;">';
			echo '<h2 style="margin-top:0;">' . esc_html( $post->post_title ) . ' <span class="dashicons dashicons-external"></span></h2>';
			echo '<p><strong>' . esc_html__( 'Ticket state:', 'link-repair-desk' ) . '</strong> ' . esc_html( LinkRede_Core::state_label( $ticket->state ) );
			if ( current_user_can( 'edit_post', (int) $post->ID ) ) {
				echo ' &nbsp; <a href="' . esc_url( get_edit_post_link( (int) $post->ID ) ) . '">' . esc_html__( 'Edit post', 'link-repair-desk' ) . '</a>';
				// Manual ticket state buttons.
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-left:12px;">';
				echo '<input type="hidden" name="action" value="linkrede_ticket_state">';
				echo '<input type="hidden" name="ticket_id" value="' . (int) $ticket->id . '">';
				wp_nonce_field( 'linkrede_ticket_state_' . (int) $ticket->id );
				echo '<select name="manual_state">';
				echo '<option value="">' . esc_html__( 'Automatic', 'link-repair-desk' ) . '</option>';
				echo '<option value="in_progress"' . selected( $ticket->manual_state, 'in_progress', false ) . '>' . esc_html__( 'In progress', 'link-repair-desk' ) . '</option>';
				echo '<option value="ignored"' . selected( $ticket->manual_state, 'ignored', false ) . '>' . esc_html__( 'Ignored', 'link-repair-desk' ) . '</option>';
				echo '</select> ';
				submit_button( __( 'Set state', 'link-repair-desk' ), 'small', 'submit', false );
				echo '</form>';
			}
			echo '</p>';

			$links = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT * FROM $links_table WHERE post_id = %d AND (check_status IN ('broken','error') OR repair_status <> 'none') ORDER BY id ASC", (int) $post->ID ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			if ( $links ) {
				echo '<table class="widefat striped"><thead><tr>';
				echo '<th>' . esc_html__( 'Link', 'link-repair-desk' ) . '</th>';
				echo '<th>' . esc_html__( 'Found', 'link-repair-desk' ) . '</th>';
				echo '<th>' . esc_html__( 'Repair', 'link-repair-desk' ) . '</th>';
				echo '</tr></thead><tbody>';
				foreach ( $links as $link ) {
					echo '<tr>';
					echo '<td><a href="' . esc_url( $link->url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $link->url ) . '</a>';
					if ( '' !== $link->anchor ) {
						echo '<br><em>' . esc_html( $link->anchor ) . '</em>';
					}
					echo '<br>' . esc_html( $link->is_internal ? __( 'Internal link', 'link-repair-desk' ) : __( 'External link', 'link-repair-desk' ) ) . '</td>';
					echo '<td>' . esc_html( $link->check_status ) . ( null !== $link->http_code ? ' (' . (int) $link->http_code . ')' : '' );
					if ( '' !== $link->before_url ) {
						echo '<br>' . esc_html__( 'Before:', 'link-repair-desk' ) . ' ' . esc_html( $link->before_url );
						echo '<br>' . esc_html__( 'After:', 'link-repair-desk' ) . ' ' . esc_html( $link->after_url );
					}
					echo '</td>';
					echo '<td>';
					if ( 'replaced_verified' === $link->repair_status ) {
						echo '<strong>' . esc_html__( 'Fixed & verified', 'link-repair-desk' ) . '</strong>';
						if ( $link->verified_at ) {
							echo '<br>' . esc_html( $link->verified_at );
						}
					} elseif ( current_user_can( 'edit_post', (int) $post->ID ) ) {
						if ( '' !== $link->wayback_url ) {
							echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:6px;">';
							echo '<input type="hidden" name="action" value="linkrede_replace_link">';
							echo '<input type="hidden" name="link_id" value="' . (int) $link->id . '">';
							echo '<input type="hidden" name="new_url" value="' . esc_attr( $link->wayback_url ) . '">';
							wp_nonce_field( 'linkrede_replace_link_' . (int) $link->id );
							submit_button( __( 'Use Wayback Machine snapshot', 'link-repair-desk' ), 'secondary', 'submit', false );
							echo '</form>';
						}
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
						echo '<input type="hidden" name="action" value="linkrede_replace_link">';
						echo '<input type="hidden" name="link_id" value="' . (int) $link->id . '">';
						wp_nonce_field( 'linkrede_replace_link_' . (int) $link->id );
						echo '<input type="url" name="new_url" class="regular-text" placeholder="https://" required> ';
						submit_button( __( 'Replace & verify', 'link-repair-desk' ), 'primary', 'submit', false );
						echo '</form>';
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:6px;">';
						echo '<input type="hidden" name="action" value="linkrede_ignore_link">';
						echo '<input type="hidden" name="link_id" value="' . (int) $link->id . '">';
						echo '<input type="hidden" name="ignored" value="' . ( 'ignored' === $link->repair_status ? '0' : '1' ) . '">';
						wp_nonce_field( 'linkrede_ignore_link_' . (int) $link->id );
						submit_button( 'ignored' === $link->repair_status ? __( 'Un-ignore link', 'link-repair-desk' ) : __( 'Ignore link', 'link-repair-desk' ), 'small', 'submit', false );
						echo '</form>';
					}
					echo '</td></tr>';
				}
				echo '</tbody></table>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	public static function render_report() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'link-repair-desk' ) );
		}
		$rows = LinkRede_Core::report_rows();
		echo '<div class="wrap"><h1>' . esc_html__( 'Repair Report', 'link-repair-desk' ) . '</h1>';
		echo '<p>' . esc_html__( 'A repair-proof record of every broken link found and every repair applied, with before/after URLs and verification results. Export it or print it for your client.', 'link-repair-desk' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px;">';
		echo '<input type="hidden" name="action" value="linkrede_export_csv">';
		wp_nonce_field( 'linkrede_export_csv' );
		submit_button( __( 'Export CSV', 'link-repair-desk' ), 'primary', 'submit', false );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" target="_blank" style="display:inline-block;">';
		echo '<input type="hidden" name="action" value="linkrede_report_print">';
		wp_nonce_field( 'linkrede_report_print' );
		submit_button( __( 'Printable report', 'link-repair-desk' ), 'secondary', 'submit', false );
		echo '</form>';
		self::render_report_table( $rows );
		echo '</div>';
	}

	private static function render_report_table( $rows ) {
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No broken links or repairs recorded yet.', 'link-repair-desk' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		$heads = array( 'Post', 'Ticket state', 'URL found (before)', 'Found as', 'Replacement (after)', 'Fixed at', 'Verified at', 'Repair status' );
		foreach ( $heads as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<td>' . esc_html( $row->post_title ) . '</td>';
			echo '<td>' . esc_html( LinkRede_Core::state_label( $row->ticket_state ) ) . '</td>';
			echo '<td>' . esc_html( '' !== $row->before_url ? $row->before_url : $row->url ) . '</td>';
			echo '<td>' . esc_html( $row->check_status ) . ( null !== $row->http_code ? ' (' . (int) $row->http_code . ')' : '' ) . '</td>';
			echo '<td>' . esc_html( $row->after_url ) . '</td>';
			echo '<td>' . esc_html( (string) $row->fixed_at ) . '</td>';
			echo '<td>' . esc_html( (string) $row->verified_at ) . '</td>';
			echo '<td>' . esc_html( $row->repair_status ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	public static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'link-repair-desk' ) );
		}
		$settings = LinkRede_Core::settings();
		echo '<div class="wrap"><h1>' . esc_html__( 'Link Repair Settings', 'link-repair-desk' ) . '</h1>';
		self::show_msg();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="linkrede_save_settings">';
		wp_nonce_field( 'linkrede_save_settings' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Posts per batch', 'link-repair-desk' ) . '</th>';
		echo '<td><input type="number" name="posts_per_batch" min="1" max="50" value="' . (int) $settings['posts_per_batch'] . '"></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Link checks per batch', 'link-repair-desk' ) . '</th>';
		echo '<td><input type="number" name="checks_per_batch" min="1" max="100" value="' . (int) $settings['checks_per_batch'] . '"></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Post types to scan', 'link-repair-desk' ) . '</th><td>';
		$types = get_post_types( array( 'public' => true ), 'objects' );
		foreach ( $types as $type ) {
			$checked = in_array( $type->name, (array) $settings['post_types'], true ) ? ' checked' : '';
			echo '<label style="display:block;"><input type="checkbox" name="post_types[]" value="' . esc_attr( $type->name ) . '"' . $checked . '> ' . esc_html( $type->labels->singular_name ) . '</label>';
		}
		echo '</td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'link-repair-desk' ) );
		echo '</form></div>';
	}
}
