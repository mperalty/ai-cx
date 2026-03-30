<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin deactivation.
 *
 * Clears scheduled events without deleting data or removing capabilities.
 */
class Deactivator {

	/**
	 * Run on plugin deactivation.
	 */
	public static function deactivate(): void {
		self::clear_cron_events();
	}

	/**
	 * Clear all plugin cron events.
	 */
	private static function clear_cron_events(): void {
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
	}
}
