<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Usage event persistence and usefulness score updates.
 *
 * Accepts single or batch usage events, validates them, persists detailed rows
 * to the aicx_usage table, and updates aggregate counters and the usefulness
 * score on the parent item row.
 */
class Usage_Logger {

	private \wpdb $db;
	private Repository $repository;

	/**
	 * V1 score delta rules.
	 *
	 * Each key maps to a signal check method; each value is the score adjustment.
	 */
	private const SCORE_DELTAS = [
		'was_selected'       => 0.01,
		'was_expanded'       => 0.02,
		'was_used_in_prompt' => 0.03,
		'output_accepted'    => 0.06,
		'feedback_up'        => 0.08,
		'edit_heavy'         => -0.04,
		'feedback_down'      => -0.10,
		'dismissed'          => -0.12,
	];

	/** Score floor. */
	private const SCORE_MIN = 0.05;

	/** Score ceiling. */
	private const SCORE_MAX = 0.95;

	/** Valid human_feedback values. */
	private const VALID_FEEDBACK = [ '', 'up', 'down', 'dismissed' ];

	/** Valid edit_distance_bucket values. */
	private const VALID_EDIT_BUCKETS = [ '', 'none', 'light', 'moderate', 'heavy' ];

	/**
	 * @param \wpdb      $db         WordPress database object.
	 * @param Repository $repository Item repository for lookups and updates.
	 */
	public function __construct( \wpdb $db, Repository $repository ) {
		$this->db         = $db;
		$this->repository = $repository;
	}

	/**
	 * Log one or more usage events.
	 *
	 * Accepts either a single event payload (with `item_id` at the top level)
	 * or a batch payload (with an `events` array).
	 *
	 * @param array $args Single event array or batch wrapper with `events` key.
	 * @return bool|\WP_Error True on success, WP_Error on failure.
	 */
	public function log( array $args ): bool|\WP_Error {
		// Determine single vs batch.
		if ( isset( $args['events'] ) && is_array( $args['events'] ) ) {
			return $this->run_in_transaction(
				fn(): bool|\WP_Error => $this->log_batch( $args['events'] )
			);
		}

		return $this->run_in_transaction(
			fn(): bool|\WP_Error => $this->log_single( $args )
		);
	}

	/**
	 * Process a batch of events.
	 *
	 * @param array[] $events Array of single-event payloads.
	 * @return bool|\WP_Error True if all succeed, first WP_Error encountered otherwise.
	 */
	private function log_batch( array $events ): bool|\WP_Error {
		if ( empty( $events ) ) {
			return new \WP_Error(
				'aicx_usage_empty_batch',
				__( 'Batch payload contains no events.', 'ai-context-registry' )
			);
		}

		foreach ( $events as $index => $event ) {
			if ( ! is_array( $event ) ) {
				return new \WP_Error(
					'aicx_usage_invalid_event',
					/* translators: %d: zero-based event index */
					sprintf( __( 'Event at index %d is not a valid array.', 'ai-context-registry' ), $index )
				);
			}

			$result = $this->log_single( $event );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Validate and persist a single usage event.
	 *
	 * @param array $event Event data.
	 * @return bool|\WP_Error True on success, WP_Error on validation or persistence failure.
	 */
	private function log_single( array $event ): bool|\WP_Error {
		// --- Validation ---
		$validated = $this->validate( $event );

		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		// Verify item exists.
		$item = $this->repository->get( $validated['item_id'] );

		if ( null === $item ) {
			return new \WP_Error(
				'aicx_usage_invalid_item',
				/* translators: %d: item ID */
				sprintf( __( 'Context item %d does not exist.', 'ai-context-registry' ), $validated['item_id'] )
			);
		}

		// --- Persist event row ---
		$now = gmdate( 'Y-m-d H:i:s' );

		$row_data = [
			'item_id'              => $validated['item_id'],
			'consumer_plugin'      => $validated['consumer_plugin'],
			'consumer_feature'     => $validated['consumer_feature'],
			'task_type'            => $validated['task_type'],
			'query_fingerprint'    => $validated['query_fingerprint'],
			'was_selected'         => $validated['was_selected'],
			'was_expanded'         => $validated['was_expanded'],
			'was_used_in_prompt'   => $validated['was_used_in_prompt'],
			'human_feedback'       => $validated['human_feedback'],
			'edit_distance_bucket' => $validated['edit_distance_bucket'],
			'created_gmt'          => $now,
		];

		$row_formats = [ '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' ];

		// output_accepted is nullable — only include when explicitly provided.
		if ( null !== $validated['output_accepted'] ) {
			$row_data['output_accepted'] = $validated['output_accepted'];
			$row_formats[]               = '%d';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $this->db->insert(
			$this->repository->usage_table(),
			$row_data,
			$row_formats
		);

		if ( false === $inserted ) {
			return new \WP_Error(
				'aicx_usage_insert_failed',
				__( 'Failed to insert usage event.', 'ai-context-registry' )
			);
		}

		// --- Score adjustment ---
		$delta = $this->compute_score_delta( $validated );
		$new_score = $this->clamp_score( (float) $item['usefulness_score'] + $delta );

		// --- Aggregate item update ---
		$aggregate_result = $this->update_item_aggregates( $validated, $new_score, $now );
		if ( is_wp_error( $aggregate_result ) ) {
			return $aggregate_result;
		}

		return true;
	}

	/**
	 * Validate a single event payload and return normalized values.
	 *
	 * @param array $event Raw event data.
	 * @return array|\WP_Error Normalized event array or WP_Error.
	 */
	private function validate( array $event ): array|\WP_Error {
		// Required fields.
		if ( empty( $event['item_id'] ) || ! is_numeric( $event['item_id'] ) ) {
			return new \WP_Error(
				'aicx_usage_missing_item_id',
				__( 'Usage event requires a valid item_id.', 'ai-context-registry' )
			);
		}

		if ( empty( $event['consumer_plugin'] ) ) {
			return new \WP_Error(
				'aicx_usage_missing_consumer',
				__( 'Usage event requires consumer_plugin.', 'ai-context-registry' )
			);
		}

		// Validate human_feedback if provided.
		$human_feedback = isset( $event['human_feedback'] ) ? sanitize_text_field( $event['human_feedback'] ) : '';
		if ( ! in_array( $human_feedback, self::VALID_FEEDBACK, true ) ) {
			return new \WP_Error(
				'aicx_usage_invalid_feedback',
				__( 'human_feedback must be one of: up, down, dismissed, or empty.', 'ai-context-registry' )
			);
		}

		// Validate edit_distance_bucket if provided.
		$edit_bucket = isset( $event['edit_distance_bucket'] ) ? sanitize_text_field( $event['edit_distance_bucket'] ) : '';
		if ( ! in_array( $edit_bucket, self::VALID_EDIT_BUCKETS, true ) ) {
			return new \WP_Error(
				'aicx_usage_invalid_edit_bucket',
				__( 'edit_distance_bucket must be one of: none, light, moderate, heavy, or empty.', 'ai-context-registry' )
			);
		}

		// Build query fingerprint: store only the hash, never raw query text.
		$query_fingerprint = '';
		if ( ! empty( $event['query'] ) ) {
			$query_fingerprint = hash( 'sha256', (string) $event['query'] );
		}

		return [
			'item_id'             => absint( $event['item_id'] ),
			'consumer_plugin'     => sanitize_text_field( $event['consumer_plugin'] ),
			'consumer_feature'    => isset( $event['consumer_feature'] ) ? sanitize_text_field( $event['consumer_feature'] ) : '',
			'task_type'           => isset( $event['task_type'] ) ? sanitize_text_field( $event['task_type'] ) : '',
			'query_fingerprint'   => $query_fingerprint,
			'was_selected'        => ! empty( $event['was_selected'] ) ? 1 : 0,
			'was_expanded'        => ! empty( $event['was_expanded'] ) ? 1 : 0,
			'was_used_in_prompt'  => ! empty( $event['was_used_in_prompt'] ) ? 1 : 0,
			'output_accepted'     => isset( $event['output_accepted'] ) ? ( $event['output_accepted'] ? 1 : 0 ) : null,
			'human_feedback'      => $human_feedback,
			'edit_distance_bucket' => $edit_bucket,
		];
	}

	/**
	 * Compute the total score delta for a validated event.
	 *
	 * @param array $event Validated event data.
	 * @return float Total delta to apply.
	 */
	private function compute_score_delta( array $event ): float {
		$delta = 0.0;

		if ( $event['was_selected'] ) {
			$delta += self::SCORE_DELTAS['was_selected'];
		}

		if ( $event['was_expanded'] ) {
			$delta += self::SCORE_DELTAS['was_expanded'];
		}

		if ( $event['was_used_in_prompt'] ) {
			$delta += self::SCORE_DELTAS['was_used_in_prompt'];
		}

		if ( 1 === $event['output_accepted'] ) {
			$delta += self::SCORE_DELTAS['output_accepted'];
		}

		if ( 'up' === $event['human_feedback'] ) {
			$delta += self::SCORE_DELTAS['feedback_up'];
		}

		if ( 'heavy' === $event['edit_distance_bucket'] ) {
			$delta += self::SCORE_DELTAS['edit_heavy'];
		}

		if ( 'down' === $event['human_feedback'] ) {
			$delta += self::SCORE_DELTAS['feedback_down'];
		}

		if ( 'dismissed' === $event['human_feedback'] ) {
			$delta += self::SCORE_DELTAS['dismissed'];
		}

		return $delta;
	}

	/**
	 * Clamp a score to the allowed range.
	 *
	 * @param float $score Raw score value.
	 * @return float Clamped score.
	 */
	private function clamp_score( float $score ): float {
		return max( self::SCORE_MIN, min( self::SCORE_MAX, $score ) );
	}

	/**
	 * Update aggregate counters and score on the item row.
	 *
	 * Uses a single UPDATE statement for efficiency.
	 *
	 * @param array  $event     Validated event data.
	 * @param float  $new_score The clamped usefulness score.
	 * @param string $now       Current GMT datetime string.
	 */
	private function update_item_aggregates( array $event, float $new_score, string $now ): bool|\WP_Error {
		$feedback_clause = '';

		if ( 'up' === $event['human_feedback'] ) {
			$feedback_clause = ', positive_feedback_count = positive_feedback_count + 1';
		} elseif ( 'down' === $event['human_feedback'] || 'dismissed' === $event['human_feedback'] ) {
			$feedback_clause = ', negative_feedback_count = negative_feedback_count + 1';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $this->db->query(
			$this->db->prepare(
				"UPDATE {$this->repository->items_table()}
				SET usage_count = usage_count + 1,
					last_used_gmt = %s,
					usefulness_score = %f
					{$feedback_clause}
				WHERE id = %d",
				$now,
				$new_score,
				$event['item_id']
			)
		);

		if ( false === $result || 0 === (int) $result ) {
			return new \WP_Error(
				'aicx_usage_aggregate_update_failed',
				__( 'Failed to update usage aggregates for the context item.', 'ai-context-registry' )
			);
		}

		return true;
	}

	/**
	 * Run a usage write operation inside a database transaction.
	 *
	 * This protects against partial writes where detailed usage rows are
	 * inserted but aggregate counters or batch siblings fail.
	 *
	 * @param callable $callback Callback that performs one logical write unit.
	 * @return bool|\WP_Error
	 */
	private function run_in_transaction( callable $callback ): bool|\WP_Error {
		$started = $this->db->query( 'START TRANSACTION' );

		if ( false === $started ) {
			return new \WP_Error(
				'aicx_usage_transaction_start_failed',
				__( 'Could not start a database transaction for usage logging.', 'ai-context-registry' )
			);
		}

		$result = $callback();

		if ( is_wp_error( $result ) || true !== $result ) {
			$this->db->query( 'ROLLBACK' );
			return is_wp_error( $result )
				? $result
				: new \WP_Error(
					'aicx_usage_transaction_failed',
					__( 'Usage logging transaction failed.', 'ai-context-registry' )
				);
		}

		$committed = $this->db->query( 'COMMIT' );

		if ( false === $committed ) {
			$this->db->query( 'ROLLBACK' );
			return new \WP_Error(
				'aicx_usage_transaction_commit_failed',
				__( 'Could not commit the usage logging transaction.', 'ai-context-registry' )
			);
		}

		return true;
	}

	/**
	 * Delete usage events older than a given number of days.
	 *
	 * This is the retention cleanup seam. Not wired to a cron schedule in v1,
	 * but the method is ready for future use by a scheduled job or WP-CLI command.
	 *
	 * @param int $days_to_keep Number of days of events to retain. Default 90.
	 * @return int Number of rows deleted.
	 */
	public function purge_old_events( int $days_to_keep = 90 ): int {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days_to_keep * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$this->db->query(
			$this->db->prepare(
				"DELETE FROM {$this->repository->usage_table()} WHERE created_gmt < %s",
				$cutoff
			)
		);

		return (int) $this->db->rows_affected;
	}
}
