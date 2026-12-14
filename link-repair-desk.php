<?php
/**
 * Plugin Name:       Link Repair Desk
 * Plugin URI:        https://wordpress.org/plugins/link-repair-desk/
 * Description:       Turn broken links into repair work: per-post repair tickets, guided fixes with Wayback Machine candidates, re-checks that close tickets only when the fix is verified, and a repair-proof report (before/after) you can hand to your client.
 * Version:           1.0.1
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            QuietHouse Studio
 * Author URI:        https://profiles.wordpress.org/quiethousestudio/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       link-repair-desk
 * Domain Path:       /languages
 *
 * Link Repair Desk is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LINKREDE_VERSION', '1.0.1' );
define( 'LINKREDE_FILE', __FILE__ );
define( 'LINKREDE_DIR', plugin_dir_path( __FILE__ ) );
define( 'LINKREDE_CRON_HOOK', 'linkrede_scan_event' );

require_once LINKREDE_DIR . 'includes/class-linkrede-core.php';
require_once LINKREDE_DIR . 'includes/class-linkrede-admin.php';

register_activation_hook( __FILE__, array( 'LinkRede_Core', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'LinkRede_Core', 'deactivate' ) );

add_action( 'init', array( 'LinkRede_Core', 'init' ) );
add_action( LINKREDE_CRON_HOOK, array( 'LinkRede_Core', 'run_scheduled_scan' ) );

if ( is_admin() ) {
	add_action( 'init', array( 'LinkRede_Admin', 'init' ) );
}
