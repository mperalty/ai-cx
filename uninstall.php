<?php
/**
 * Uninstall handler for AI Context Registry.
 *
 * Removes all plugin data: tables, options, capabilities, and scheduled events.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Drop all custom tables.
$tables = [
	$wpdb->prefix . 'aicx_items',
	$wpdb->prefix . 'aicx_item_facets',
	$wpdb->prefix . 'aicx_usage',
	$wpdb->prefix . 'aicx_reviews',
];

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}

// Delete plugin options.
delete_option( 'aicx_db_version' );

// Remove plugin capabilities from all roles.
$capabilities = [
	'manage_ai_context',
	'edit_ai_context',
	'review_ai_context',
	'read_ai_context_internal',
	'read_ai_context_restricted',
];

$roles = wp_roles();
foreach ( $roles->role_objects as $role ) {
	foreach ( $capabilities as $cap ) {
		$role->remove_cap( $cap );
	}
}

// Clear any remaining scheduled events.
$events = [
	'aicx_nightly_stale_scan',
	'aicx_nightly_unused_scan',
	'aicx_weekly_duplicate_scan',
];

foreach ( $events as $hook ) {
	$timestamp = wp_next_scheduled( $hook );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, $hook );
	}
}
