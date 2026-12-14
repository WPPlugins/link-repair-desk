<?php
/**
 * Uninstall cleanup for Link Repair Desk.
 *
 * Removes the plugin's tables, options and scheduled cron event.
 * Post content is never touched: links already repaired stay repaired.
 *
 * @package LinkRepairDesk
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$timestamp = wp_next_scheduled( 'linkrede_scan_event' );
if ( $timestamp ) {
	wp_unschedule_event( $timestamp, 'linkrede_scan_event' );
}

delete_option( 'linkrede_settings' );
delete_option( 'linkrede_scan_queue' );

global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'linkrede_links' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'linkrede_tickets' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
