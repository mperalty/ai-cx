<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin activation tasks.
 *
 * Creates tables, seeds options, registers capabilities, and schedules cron events.
 */
class Activator {

	/**
	 * Plugin capabilities.
	 *
	 * @var string[]
	 */
	private const CAPABILITIES = [
		'manage_ai_context',
		'edit_ai_context',
		'review_ai_context',
		'read_ai_context_internal',
		'read_ai_context_restricted',
	];

	/**
	 * Run on plugin activation.
	 */
	public static function activate(): void {
		self::create_tables();
		self::seed_options();
		self::register_capabilities();
		self::schedule_cron_events();
	}

	/**
	 * Create all custom tables via Schema.
	 */
	private static function create_tables(): void {
		Schema::create_tables();
	}

	/**
	 * Seed the database version option.
	 */
	private static function seed_options(): void {
		update_option( 'aicx_db_version', AICX_DB_VERSION, true );
	}

	/**
	 * Register plugin capabilities on the Administrator role.
	 */
	private static function register_capabilities(): void {
		$admin_role = get_role( 'administrator' );

		if ( ! $admin_role ) {
			return;
		}

		foreach ( self::CAPABILITIES as $cap ) {
			$admin_role->add_cap( $cap );
		}
	}

	/**
	 * Schedule plugin cron events if not already scheduled.
	 */
	private static function schedule_cron_events(): void {
		if ( ! wp_next_scheduled( 'aicx_nightly_stale_scan' ) ) {
			wp_schedule_event( time(), 'daily', 'aicx_nightly_stale_scan' );
		}

		if ( ! wp_next_scheduled( 'aicx_nightly_unused_scan' ) ) {
			wp_schedule_event( time(), 'daily', 'aicx_nightly_unused_scan' );
		}

		if ( ! wp_next_scheduled( 'aicx_weekly_duplicate_scan' ) ) {
			wp_schedule_event( time(), 'weekly', 'aicx_weekly_duplicate_scan' );
		}
	}

	/**
	 * Get the list of plugin capabilities.
	 *
	 * @return string[]
	 */
	public static function get_capabilities(): array {
		return self::CAPABILITIES;
	}
}
