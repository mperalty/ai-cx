<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hygiene scans and review queue CRUD.
 *
 * Creates review records for stale, unused, and duplicate content.
 * All scan methods are chunked, resumable, and never mutate item data.
 */
class Review_Engine {

	private Repository $repository;
	private \wpdb $db;

	/** Valid review types in v1. */
	public const VALID_REVIEW_TYPES = [ 'stale', 'unused', 'duplicate' ];

	/** Valid review statuses. */
	public const VALID_REVIEW_STATUSES = [ 'open', 'resolved' ];

	/** Valid severity levels. */
	public const VALID_SEVERITIES = [ 'low', 'medium', 'high' ];

	/** Default stale threshold for time-sensitive items (days). */
	private const STALE_TIME_SENSITIVE_DAYS = 90;

	/** Default review policy threshold (days since last review). */
	private const REVIEW_POLICY_DAYS = 365;

	/** Default unused threshold (days). */
	private const UNUSED_THRESHOLD_DAYS = 180;

	/** Default usefulness score ceiling for unused detection. */
	private const UNUSED_SCORE_THRESHOLD = 0.30;

	/** Default manual priority ceiling for unused detection. */
	private const UNUSED_PRIORITY_THRESHOLD = 3;

	/** Default chunk size for scan operations. */
	private const DEFAULT_CHUNK_SIZE = 100;

	/**
	 * @param Repository $repository Context repository service.
	 * @param \wpdb $db WordPress database object.
	 */
	public function __construct( Repository $repository, \wpdb $db ) {
		$this->repository = $repository;
		$this->db         = $db;
	}

	// =========================================================================
	// Table-name helpers.
	// =========================================================================

	private function reviews_table(): string {
		return Schema::get_table_name( 'reviews' );
	}

	private function items_table(): string {
		return Schema::get_table_name( 'items' );
	}

	// =========================================================================
	// Review CRUD.
	// =========================================================================

	/**
	 * Get review queue items.
	 *
	 * @param array $args {
	 *     @type string $status      Filter by review status. Default 'open'.
	 *     @type string $review_type Filter by review type (stale, unused, duplicate).
	 *     @type string $severity    Filter by severity (low, medium, high).
	 *     @type int    $item_id     Filter by item ID.
	 *     @type int    $per_page    Results per page. Default 20.
	 *     @type int    $offset      Offset for pagination. Default 0.
	 *     @type string $orderby     Column to sort by. Default 'created_gmt'.
	 *     @type string $order       Sort direction. Default 'DESC'.
	 * }
	 * @return array Array of review objects.
	 */
	public function get_queue( array $args = [] ): array {
		$defaults = [
			'status'      => 'open',
			'review_type' => '',
			'severity'    => '',
			'item_id'     => 0,
			'per_page'    => 20,
			'offset'      => 0,
			'orderby'     => 'created_gmt',
			'order'       => 'DESC',
		];

		$args  = wp_parse_args( $args, $defaults );
		$table = $this->reviews_table();

		$where  = [];
		$values = [];

		if ( '' !== $args['status'] && in_array( $args['status'], self::VALID_REVIEW_STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		if ( '' !== $args['review_type'] && in_array( $args['review_type'], self::VALID_REVIEW_TYPES, true ) ) {
			$where[]  = 'review_type = %s';
			$values[] = $args['review_type'];
		}

		if ( '' !== $args['severity'] && in_array( $args['severity'], self::VALID_SEVERITIES, true ) ) {
			$where[]  = 'severity = %s';
			$values[] = $args['severity'];
		}

		if ( $args['item_id'] > 0 ) {
			$where[]  = 'item_id = %d';
			$values[] = (int) $args['item_id'];
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		$allowed_orderby = [ 'id', 'item_id', 'review_type', 'severity', 'status', 'created_gmt', 'resolved_gmt' ];
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_gmt';
		$order           = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';

		$per_page = max( 1, (int) $args['per_page'] );
		$offset   = max( 0, (int) $args['offset'] );

		$values[] = $per_page;
		$values[] = $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $this->db->prepare(
			"SELECT * FROM {$table} {$where_clause} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
			...$values
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $this->db->get_results( $sql );
	}

	/**
	 * Count review queue items matching filters.
	 *
	 * @param array $args Same filters as get_queue() minus pagination/sorting.
	 * @return int Count of matching reviews.
	 */
	public function count_queue( array $args = [] ): int {
		$defaults = [
			'status'      => 'open',
			'review_type' => '',
			'severity'    => '',
			'item_id'     => 0,
		];

		$args  = wp_parse_args( $args, $defaults );
		$table = $this->reviews_table();

		$where  = [];
		$values = [];

		if ( '' !== $args['status'] && in_array( $args['status'], self::VALID_REVIEW_STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		if ( '' !== $args['review_type'] && in_array( $args['review_type'], self::VALID_REVIEW_TYPES, true ) ) {
			$where[]  = 'review_type = %s';
			$values[] = $args['review_type'];
		}

		if ( '' !== $args['severity'] && in_array( $args['severity'], self::VALID_SEVERITIES, true ) ) {
			$where[]  = 'severity = %s';
			$values[] = $args['severity'];
		}

		if ( $args['item_id'] > 0 ) {
			$where[]  = 'item_id = %d';
			$values[] = (int) $args['item_id'];
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		if ( ! empty( $values ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sql = $this->db->prepare( "SELECT COUNT(*) FROM {$table} {$where_clause}", ...$values );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sql = "SELECT COUNT(*) FROM {$table}";
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->db->get_var( $sql );
	}

	/**
	 * Get a single review by ID.
	 *
	 * @param int $review_id Review ID.
	 * @return object|null Review object or null if not found.
	 */
	public function get_review( int $review_id ): ?object {
		$table = $this->reviews_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$table} WHERE id = %d", $review_id )
		);

		return $row ?: null;
	}

	/**
	 * Resolve an open review.
	 *
	 * @param int $review_id Review ID.
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	public function resolve_review( int $review_id ): true|\WP_Error {
		$review = $this->get_review( $review_id );

		if ( ! $review ) {
			return new \WP_Error(
				'aicx_review_not_found',
				__( 'Review not found.', 'ai-context-registry' )
			);
		}

		if ( 'resolved' === $review->status ) {
			return new \WP_Error(
				'aicx_review_already_resolved',
				__( 'Review is already resolved.', 'ai-context-registry' )
			);
		}

		$table = $this->reviews_table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$updated = $this->db->update(
			$table,
			[
				'status'       => 'resolved',
				'resolved_gmt' => $now,
			],
			[ 'id' => $review_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			return new \WP_Error(
				'aicx_review_resolve_failed',
				__( 'Failed to resolve review.', 'ai-context-registry' )
			);
		}

		return true;
	}

	// =========================================================================
	// Duplicate-open-review protection.
	// =========================================================================

	/**
	 * Check whether an open review exists for a given item and review type.
	 *
	 * @param int    $item_id     Context item ID.
	 * @param string $review_type Review type (stale, unused, duplicate).
	 * @return bool True if an open review already exists.
	 */
	public function review_exists( int $item_id, string $review_type ): bool {
		$table = $this->reviews_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE item_id = %d AND review_type = %s AND status = 'open'",
				$item_id,
				$review_type
			)
		);

		return (int) $count > 0;
	}

	// =========================================================================
	// Internal: create a review record.
	// =========================================================================

	/**
	 * Create a review record if no open review of the same type exists for the item.
	 *
	 * @param int    $item_id     Context item ID.
	 * @param string $review_type One of 'stale', 'unused', 'duplicate'.
	 * @param string $severity    One of 'low', 'medium', 'high'.
	 * @param array  $details     Machine-readable details for details_json.
	 * @return int|false New review ID, or false if skipped or failed.
	 */
	private function create_review( int $item_id, string $review_type, string $severity, array $details ): int|false {
		if ( $this->review_exists( $item_id, $review_type ) ) {
			return false;
		}

		$table = $this->reviews_table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$inserted = $this->db->insert(
			$table,
			[
				'item_id'      => $item_id,
				'review_type'  => $review_type,
				'severity'     => $severity,
				'details_json' => wp_json_encode( $details ),
				'status'       => 'open',
				'created_gmt'  => $now,
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s' ]
		);

		if ( false === $inserted ) {
			return false;
		}

		return (int) $this->db->insert_id;
	}

	// =========================================================================
	// Scan: stale items.
	// =========================================================================

	/**
	 * Scan for stale active items and create review records.
	 *
	 * Flags active items when any of:
	 * - freshness_class is 'time_sensitive' and updated_gmt older than threshold.
	 * - review_after_gmt is in the past.
	 * - last_reviewed_gmt is null (and item is old enough) or older than policy threshold.
	 *
	 * @param array $args {
	 *     @type int $time_sensitive_days Days threshold for time-sensitive staleness. Default 90.
	 *     @type int $review_policy_days  Days threshold for review policy. Default 365.
	 *     @type int $limit               Max items to process per chunk. Default 100.
	 *     @type int $offset              Offset for chunked execution. Default 0.
	 * }
	 * @return int Number of new review records created.
	 */
	public function scan_stale_items( array $args = [] ): int {
		$defaults = [
			'time_sensitive_days' => self::STALE_TIME_SENSITIVE_DAYS,
			'review_policy_days'  => self::REVIEW_POLICY_DAYS,
			'limit'               => self::DEFAULT_CHUNK_SIZE,
			'offset'              => 0,
		];

		$args  = wp_parse_args( $args, $defaults );
		$table = $this->items_table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$time_sensitive_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( (int) $args['time_sensitive_days'] * DAY_IN_SECONDS ) );
		$review_policy_cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( (int) $args['review_policy_days'] * DAY_IN_SECONDS ) );

		$limit  = max( 1, (int) $args['limit'] );
		$offset = max( 0, (int) $args['offset'] );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, freshness_class, updated_gmt, review_after_gmt, last_reviewed_gmt, created_gmt
				FROM {$table}
				WHERE status = 'active'
				AND (
					(freshness_class = 'time_sensitive' AND updated_gmt < %s)
					OR (review_after_gmt IS NOT NULL AND review_after_gmt < %s)
					OR (last_reviewed_gmt IS NULL AND created_gmt < %s)
					OR (last_reviewed_gmt IS NOT NULL AND last_reviewed_gmt < %s)
				)
				ORDER BY id ASC
				LIMIT %d OFFSET %d",
				$time_sensitive_cutoff,
				$now,
				$review_policy_cutoff,
				$review_policy_cutoff,
				$limit,
				$offset
			)
		);

		$created = 0;

		foreach ( $items as $item ) {
			$reason = $this->determine_stale_reason( $item, $time_sensitive_cutoff, $now, $review_policy_cutoff );

			$details = [
				'reason'            => $reason,
				'freshness_class'   => $item->freshness_class,
				'updated_gmt'      => $item->updated_gmt,
				'review_after_gmt' => $item->review_after_gmt,
				'last_reviewed_gmt' => $item->last_reviewed_gmt,
			];

			$severity = 'review_overdue' === $reason ? 'medium' : 'low';

			$review_id = $this->create_review( (int) $item->id, 'stale', $severity, $details );

			if ( false !== $review_id ) {
				++$created;
			}
		}

		return $created;
	}

	/**
	 * Determine the primary reason an item is stale.
	 *
	 * @param object $item           Item row from the database.
	 * @param string $ts_cutoff      Time-sensitive cutoff datetime.
	 * @param string $now            Current datetime.
	 * @param string $policy_cutoff  Review policy cutoff datetime.
	 * @return string Stale reason identifier.
	 */
	private function determine_stale_reason( object $item, string $ts_cutoff, string $now, string $policy_cutoff ): string {
		if ( null !== $item->review_after_gmt && '' !== $item->review_after_gmt && $item->review_after_gmt < $now ) {
			return 'review_overdue';
		}

		if ( 'time_sensitive' === $item->freshness_class && $item->updated_gmt < $ts_cutoff ) {
			return 'time_sensitive_outdated';
		}

		if ( null === $item->last_reviewed_gmt || '' === $item->last_reviewed_gmt ) {
			return 'never_reviewed';
		}

		return 'review_policy_exceeded';
	}

	// =========================================================================
	// Scan: unused items.
	// =========================================================================

	/**
	 * Scan for unused low-value active items and create review records.
	 *
	 * Flags active items when ALL conditions are true:
	 * - Never used or not used within threshold days.
	 * - usefulness_score below score threshold.
	 * - manual_priority at or below priority threshold.
	 *
	 * @param array $args {
	 *     @type int   $unused_days        Days threshold for unused detection. Default 180.
	 *     @type float $score_threshold    Usefulness score ceiling. Default 0.30.
	 *     @type int   $priority_threshold Manual priority ceiling. Default 3.
	 *     @type int   $limit              Max items to process per chunk. Default 100.
	 *     @type int   $offset             Offset for chunked execution. Default 0.
	 * }
	 * @return int Number of new review records created.
	 */
	public function scan_unused_items( array $args = [] ): int {
		$defaults = [
			'unused_days'        => self::UNUSED_THRESHOLD_DAYS,
			'score_threshold'    => self::UNUSED_SCORE_THRESHOLD,
			'priority_threshold' => self::UNUSED_PRIORITY_THRESHOLD,
			'limit'              => self::DEFAULT_CHUNK_SIZE,
			'offset'             => 0,
		];

		$args  = wp_parse_args( $args, $defaults );
		$table = $this->items_table();

		$unused_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( (int) $args['unused_days'] * DAY_IN_SECONDS ) );

		$limit  = max( 1, (int) $args['limit'] );
		$offset = max( 0, (int) $args['offset'] );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, last_used_gmt, usefulness_score, manual_priority
				FROM {$table}
				WHERE status = 'active'
				AND (last_used_gmt IS NULL OR last_used_gmt < %s)
				AND usefulness_score < %f
				AND manual_priority <= %d
				ORDER BY id ASC
				LIMIT %d OFFSET %d",
				$unused_cutoff,
				(float) $args['score_threshold'],
				(int) $args['priority_threshold'],
				$limit,
				$offset
			)
		);

		$created = 0;

		foreach ( $items as $item ) {
			$details = [
				'reason'           => 'unused_low_value',
				'last_used_gmt'    => $item->last_used_gmt,
				'usefulness_score' => (float) $item->usefulness_score,
				'manual_priority'  => (int) $item->manual_priority,
				'unused_days'      => (int) $args['unused_days'],
			];

			$review_id = $this->create_review( (int) $item->id, 'unused', 'low', $details );

			if ( false !== $review_id ) {
				++$created;
			}
		}

		return $created;
	}

	// =========================================================================
	// Scan: duplicates.
	// =========================================================================

	/**
	 * Scan for exact duplicate active items and create review records.
	 *
	 * Groups active items by canonical_hash and flags all but the oldest
	 * (lowest ID) item in each group.
	 *
	 * @param array $args {
	 *     @type int $limit  Max duplicate groups to process per chunk. Default 100.
	 *     @type int $offset Offset for chunked execution (groups, not rows). Default 0.
	 * }
	 * @return int Number of new review records created.
	 */
	public function scan_duplicates( array $args = [] ): int {
		$defaults = [
			'limit'  => self::DEFAULT_CHUNK_SIZE,
			'offset' => 0,
		];

		$args  = wp_parse_args( $args, $defaults );
		$table = $this->items_table();

		$limit  = max( 1, (int) $args['limit'] );
		$offset = max( 0, (int) $args['offset'] );

		// Find canonical_hash values with 2+ active items.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$groups = $this->db->get_results(
			$this->db->prepare(
				"SELECT canonical_hash, MIN(id) AS canonical_id
				FROM {$table}
				WHERE status = 'active'
				AND canonical_hash != ''
				GROUP BY canonical_hash
				HAVING COUNT(*) > 1
				ORDER BY canonical_hash ASC
				LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		$created = 0;

		foreach ( $groups as $group ) {
			// Get all non-canonical items in this group.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$duplicates = $this->db->get_results(
				$this->db->prepare(
					"SELECT id FROM {$table}
					WHERE status = 'active'
					AND canonical_hash = %s
					AND id != %d
					ORDER BY id ASC",
					$group->canonical_hash,
					(int) $group->canonical_id
				)
			);

			foreach ( $duplicates as $dup ) {
				$details = [
					'reason'            => 'exact_duplicate',
					'canonical_item_id' => (int) $group->canonical_id,
					'canonical_hash'    => $group->canonical_hash,
				];

				$review_id = $this->create_review( (int) $dup->id, 'duplicate', 'medium', $details );

				if ( false !== $review_id ) {
					++$created;
				}
			}
		}

		return $created;
	}

	// =========================================================================
	// CLI-compatible entry point.
	// =========================================================================

	/**
	 * Run a scan by type name.
	 *
	 * Provides a single entry point for CLI commands and cron handlers.
	 *
	 * @param string $type One of 'stale', 'unused', 'duplicate'.
	 * @param array  $args Scan arguments passed to the specific scan method.
	 * @return int|\WP_Error Count of new reviews created, or WP_Error for invalid type.
	 */
	public function run_scan( string $type, array $args = [] ): int|\WP_Error {
		return match ( $type ) {
			'stale'     => $this->scan_stale_items( $args ),
			'unused'    => $this->scan_unused_items( $args ),
			'duplicate' => $this->scan_duplicates( $args ),
			default     => new \WP_Error(
				'aicx_invalid_scan_type',
				sprintf(
					/* translators: %s: The invalid scan type. */
					__( 'Invalid scan type: %s. Valid types are: stale, unused, duplicate.', 'ai-context-registry' ),
					$type
				)
			),
		};
	}
}
