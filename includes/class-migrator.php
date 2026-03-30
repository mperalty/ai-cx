<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles runtime schema and data migrations.
 *
 * Compares the stored database version against AICX_DB_VERSION
 * and runs dbDelta plus any explicit migration steps when they differ.
 */
class Migrator {

	/**
	 * Check whether a migration is needed and run it.
	 *
	 * Called during normal plugin bootstrap (not just activation)
	 * so that plugin updates via the updater still trigger schema changes.
	 */
	public static function maybe_upgrade(): void {
		$stored_version = (int) get_option( 'aicx_db_version', 0 );

		if ( $stored_version >= AICX_DB_VERSION ) {
			return;
		}

		// Always run dbDelta to apply additive schema changes.
		Schema::create_tables();

		// Run explicit step methods for data backfills.
		try {
			self::run_steps( $stored_version );
		} catch ( \RuntimeException $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'AICX migration error: ' . $e->getMessage() );
			}
			// Do not update the version — allow retry on next load.
			return;
		}

		update_option( 'aicx_db_version', AICX_DB_VERSION, true );
	}

	/**
	 * Run explicit migration steps between the stored version and current.
	 *
	 * @param int $from_version The version the database is currently at.
	 */
	private static function run_steps( int $from_version ): void {
		// No migration steps needed for v1.
		// Future migrations go here, e.g.:
		// if ( $from_version < 2 ) { self::upgrade_to_2(); }
	}
}
