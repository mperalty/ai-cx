<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages custom table definitions and helpers.
 */
class Schema {

	/**
	 * Get the full table name for a given suffix.
	 *
	 * @param string $suffix Table suffix without prefix (e.g. 'items').
	 * @return string Full table name including $wpdb->prefix.
	 */
	public static function get_table_name( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'aicx_' . $suffix;
	}

	/**
	 * Get all table definitions as dbDelta-compatible SQL.
	 *
	 * @return array<string, string> Keyed by table suffix.
	 */
	public static function get_table_definitions(): array {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$items_table     = self::get_table_name( 'items' );
		$facets_table    = self::get_table_name( 'item_facets' );
		$usage_table     = self::get_table_name( 'usage' );
		$reviews_table   = self::get_table_name( 'reviews' );

		$tables = [];

		// aicx_items: canonical context records.
		$tables['items'] = "CREATE TABLE {$items_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(255) NOT NULL DEFAULT '',
			content_raw longtext NOT NULL,
			content_summary text NOT NULL,
			content_compact text NOT NULL,
			source_type varchar(64) NOT NULL DEFAULT '',
			source_ref varchar(255) NOT NULL DEFAULT '',
			source_uid varchar(64) DEFAULT NULL,
			source_checksum varchar(64) NOT NULL DEFAULT '',
			freshness_class varchar(20) NOT NULL DEFAULT 'evergreen',
			sensitivity varchar(20) NOT NULL DEFAULT 'public',
			manual_priority tinyint(4) NOT NULL DEFAULT 0,
			usefulness_score decimal(8,4) NOT NULL DEFAULT 0.0000,
			usage_count bigint(20) unsigned NOT NULL DEFAULT 0,
			positive_feedback_count bigint(20) unsigned NOT NULL DEFAULT 0,
			negative_feedback_count bigint(20) unsigned NOT NULL DEFAULT 0,
			last_used_gmt datetime DEFAULT NULL,
			last_reviewed_gmt datetime DEFAULT NULL,
			review_after_gmt datetime DEFAULT NULL,
			token_estimate_raw int(10) unsigned NOT NULL DEFAULT 0,
			token_estimate_summary int(10) unsigned NOT NULL DEFAULT 0,
			token_estimate_compact int(10) unsigned NOT NULL DEFAULT 0,
			canonical_hash varchar(64) NOT NULL DEFAULT '',
			duplicate_of_id bigint(20) unsigned DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			created_gmt datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_gmt datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY source_uid (source_uid),
			KEY canonical_hash (canonical_hash),
			KEY status_sensitivity_freshness (status, sensitivity, freshness_class),
			KEY review_after_gmt (review_after_gmt),
			KEY last_used_gmt (last_used_gmt),
			KEY duplicate_of_id (duplicate_of_id)
		) {$charset_collate};";

		// aicx_item_facets: normalized task/domain/audience lookup rows.
		$tables['item_facets'] = "CREATE TABLE {$facets_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			item_id bigint(20) unsigned NOT NULL,
			facet_type varchar(64) NOT NULL DEFAULT '',
			facet_value varchar(255) NOT NULL DEFAULT '',
			created_gmt datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY item_facet_value (item_id, facet_type, facet_value),
			KEY facet_lookup (facet_type, facet_value, item_id)
		) {$charset_collate};";

		// aicx_usage: detailed feedback events with bounded retention.
		$tables['usage'] = "CREATE TABLE {$usage_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			item_id bigint(20) unsigned NOT NULL,
			consumer_plugin varchar(128) NOT NULL DEFAULT '',
			consumer_feature varchar(128) NOT NULL DEFAULT '',
			task_type varchar(64) NOT NULL DEFAULT '',
			query_fingerprint varchar(64) NOT NULL DEFAULT '',
			was_selected tinyint(1) NOT NULL DEFAULT 0,
			was_expanded tinyint(1) NOT NULL DEFAULT 0,
			was_used_in_prompt tinyint(1) NOT NULL DEFAULT 0,
			output_accepted tinyint(1) DEFAULT NULL,
			human_feedback varchar(20) NOT NULL DEFAULT '',
			edit_distance_bucket varchar(20) NOT NULL DEFAULT '',
			created_gmt datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY item_created (item_id, created_gmt),
			KEY consumer_created (consumer_plugin, created_gmt)
		) {$charset_collate};";

		// aicx_reviews: non-destructive hygiene queue.
		$tables['reviews'] = "CREATE TABLE {$reviews_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			item_id bigint(20) unsigned NOT NULL,
			review_type varchar(32) NOT NULL DEFAULT '',
			severity varchar(20) NOT NULL DEFAULT 'low',
			details_json text NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'open',
			created_gmt datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			resolved_gmt datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY item_type_status (item_id, review_type, status),
			KEY status_severity_created (status, severity, created_gmt)
		) {$charset_collate};";

		return $tables;
	}

	/**
	 * Run dbDelta for all table definitions.
	 */
	public static function create_tables(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( self::get_table_definitions() as $sql ) {
			dbDelta( $sql );
		}
	}
}
