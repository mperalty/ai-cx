<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Item CRUD, facet persistence, and source upsert logic.
 *
 * All direct reads and writes for context items and their normalized facets
 * go through this class. No other class should issue raw SQL for item persistence.
 */
class Repository {

	private \wpdb $db;

	/** Valid status values. */
	public const VALID_STATUSES = [ 'active', 'needs_review', 'archived' ];

	/** Valid freshness_class values. */
	public const VALID_FRESHNESS = [ 'evergreen', 'time_sensitive' ];

	/** Valid sensitivity values. */
	public const VALID_SENSITIVITY = [ 'public', 'internal', 'restricted' ];

	/** Maps public-facing array keys to facet_type column values. */
	private const FACET_KEY_MAP = [
		'task_types' => 'task_type',
		'domains'    => 'domain',
		'audiences'  => 'audience',
	];

	/**
	 * Sortable columns allowed in query() ORDER BY clauses.
	 *
	 * @var array<string, string>
	 */
	private const SORTABLE_COLUMNS = [
		'id'               => 'i.id',
		'title'            => 'i.title',
		'status'           => 'i.status',
		'manual_priority'  => 'i.manual_priority',
		'usefulness_score' => 'i.usefulness_score',
		'usage_count'      => 'i.usage_count',
		'created_gmt'      => 'i.created_gmt',
		'updated_gmt'      => 'i.updated_gmt',
		'last_used_gmt'    => 'i.last_used_gmt',
	];

	/**
	 * @param \wpdb $db WordPress database object.
	 */
	public function __construct( \wpdb $db ) {
		$this->db = $db;
	}

	// =========================================================================
	// Table-name helpers.
	// =========================================================================

	public function items_table(): string {
		return Schema::get_table_name( 'items' );
	}

	public function facets_table(): string {
		return Schema::get_table_name( 'item_facets' );
	}

	public function usage_table(): string {
		return Schema::get_table_name( 'usage' );
	}

	public function reviews_table(): string {
		return Schema::get_table_name( 'reviews' );
	}

	// =========================================================================
	// Input normalization helpers.
	// =========================================================================

	/**
	 * Normalize content for storage.
	 *
	 * - Normalizes line endings to LF.
	 * - Trims leading/trailing whitespace.
	 * - Collapses runs of 3+ consecutive newlines to 2.
	 */
	public function normalize_content( string $content ): string {
		$content = str_replace( [ "\r\n", "\r" ], "\n", $content );
		$content = trim( $content );
		$content = preg_replace( '/\n{3,}/', "\n\n", $content );

		return $content;
	}

	/**
	 * Estimate token count from content.
	 *
	 * Uses ceil( word_count * 1.35 ) as a portable heuristic.
	 */
	public function estimate_tokens( string $content ): int {
		if ( '' === $content ) {
			return 0;
		}

		$word_count = str_word_count( $content );
		return (int) ceil( $word_count * 1.35 );
	}

	/**
	 * Normalize an array of facet values to lowercase slug-like strings.
	 *
	 * - Converts to lowercase.
	 * - Replaces non-alphanumeric characters with hyphens.
	 * - Collapses consecutive hyphens.
	 * - Removes empty values and duplicates.
	 */
	public function normalize_facet_values( array $values ): array {
		$normalized = [];

		foreach ( $values as $value ) {
			$value = strtolower( trim( (string) $value ) );
			$value = preg_replace( '/[^a-z0-9-]/', '-', $value );
			$value = preg_replace( '/-+/', '-', $value );
			$value = trim( $value, '-' );

			if ( '' !== $value ) {
				$normalized[] = $value;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Normalize facet input keys for item write operations.
	 *
	 * Canonical write keys are:
	 * - task_types
	 * - domains
	 * - audiences
	 *
	 * Backward-compatible singular aliases are accepted and normalized here.
	 */
	private function normalize_write_facet_args( array $data ): array {
		$aliases = [
			'task_type' => 'task_types',
			'domain'    => 'domains',
			'audience'  => 'audiences',
		];

		foreach ( $aliases as $alias => $canonical ) {
			if ( array_key_exists( $canonical, $data ) || ! array_key_exists( $alias, $data ) ) {
				continue;
			}

			$data[ $canonical ] = is_array( $data[ $alias ] ) ? $data[ $alias ] : [ $data[ $alias ] ];
		}

		return $data;
	}

	/**
	 * Build a source UID from source type and ref.
	 *
	 * @return string|null SHA-256 hash, or null when source info is incomplete.
	 */
	public function build_source_uid( string $source_type, string $source_ref ): ?string {
		$source_type = trim( $source_type );
		$source_ref  = trim( $source_ref );

		if ( '' === $source_type || '' === $source_ref ) {
			return null;
		}

		return hash( 'sha256', $source_type . '|' . $source_ref );
	}

	// =========================================================================
	// Insert.
	// =========================================================================

	/**
	 * Insert a new context item.
	 *
	 * @param array $data Item data. Required keys: title, content_raw.
	 * @return int|\WP_Error The new item ID on success, or WP_Error.
	 */
	public function insert( array $data ): int|\WP_Error {
		$data = $this->normalize_write_facet_args( $data );

		if ( empty( $data['title'] ) ) {
			return new \WP_Error(
				'aicx_missing_title',
				__( 'Title is required.', 'ai-context-registry' )
			);
		}

		if ( empty( $data['content_raw'] ) ) {
			return new \WP_Error(
				'aicx_missing_content',
				__( 'Raw content is required.', 'ai-context-registry' )
			);
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// Normalize content fields.
		$content_raw     = $this->normalize_content( $data['content_raw'] );
		$content_summary = $this->normalize_content( $data['content_summary'] ?? '' );
		$content_compact = $this->normalize_content( $data['content_compact'] ?? '' );

		// Validate enums with safe defaults.
		$status          = $this->validate_enum( $data['status'] ?? 'active', self::VALID_STATUSES, 'active' );
		$freshness_class = $this->validate_enum( $data['freshness_class'] ?? 'evergreen', self::VALID_FRESHNESS, 'evergreen' );
		$sensitivity     = $this->validate_enum( $data['sensitivity'] ?? 'public', self::VALID_SENSITIVITY, 'public' );
		$manual_priority = $this->clamp_int( (int) ( $data['manual_priority'] ?? 5 ), 1, 10 );
		$usefulness      = isset( $data['usefulness_score'] ) ? (float) $data['usefulness_score'] : 0.50;

		// Source fields.
		$source_type     = sanitize_text_field( $data['source_type'] ?? '' );
		$source_ref      = sanitize_text_field( $data['source_ref'] ?? '' );
		$source_uid      = $this->build_source_uid( $source_type, $source_ref );
		$source_checksum = sanitize_text_field( $data['source_checksum'] ?? '' );

		if ( '' === $source_checksum && '' !== $source_type ) {
			$source_checksum = hash( 'sha256', $content_raw );
		}

		// Computed fields.
		$canonical_hash         = hash( 'sha256', $content_raw );
		$token_estimate_raw     = $this->estimate_tokens( $content_raw );
		$token_estimate_summary = $this->estimate_tokens( $content_summary );
		$token_estimate_compact = $this->estimate_tokens( $content_compact );

		// Duplicate detection by canonical_hash.
		$duplicate_of_id = null;
		$existing_dup    = $this->get_by_hash( $canonical_hash );
		if ( null !== $existing_dup ) {
			$duplicate_of_id = (int) $existing_dup['id'];
		}

		// Build the row for $wpdb->insert().
		// Nullable columns (source_uid, duplicate_of_id, review timestamps) are
		// omitted from this array when NULL so MySQL applies DEFAULT NULL.
		$row = [
			'title'                   => sanitize_text_field( $data['title'] ),
			'content_raw'             => $content_raw,
			'content_summary'         => $content_summary,
			'content_compact'         => $content_compact,
			'source_type'             => $source_type,
			'source_ref'              => $source_ref,
			'source_checksum'         => $source_checksum,
			'freshness_class'         => $freshness_class,
			'sensitivity'             => $sensitivity,
			'manual_priority'         => $manual_priority,
			'usefulness_score'        => $usefulness,
			'usage_count'             => 0,
			'positive_feedback_count' => 0,
			'negative_feedback_count' => 0,
			'token_estimate_raw'      => $token_estimate_raw,
			'token_estimate_summary'  => $token_estimate_summary,
			'token_estimate_compact'  => $token_estimate_compact,
			'canonical_hash'          => $canonical_hash,
			'status'                  => $status,
			'created_gmt'             => $now,
			'updated_gmt'             => $now,
		];

		$formats = [
			'%s', '%s', '%s', '%s', // title, content_raw, summary, compact
			'%s', '%s', '%s',       // source_type, source_ref, source_checksum
			'%s', '%s',             // freshness_class, sensitivity
			'%d', '%f',             // manual_priority, usefulness_score
			'%d', '%d', '%d',       // counters
			'%d', '%d', '%d',       // token estimates
			'%s', '%s',             // canonical_hash, status
			'%s', '%s',             // created_gmt, updated_gmt
		];

		// Conditionally add nullable columns.
		if ( null !== $source_uid ) {
			$row['source_uid'] = $source_uid;
			$formats[]         = '%s';
		}

		if ( null !== $duplicate_of_id ) {
			$row['duplicate_of_id'] = $duplicate_of_id;
			$formats[]              = '%d';
		}

		if ( ! empty( $data['review_after_gmt'] ) ) {
			$row['review_after_gmt'] = sanitize_text_field( $data['review_after_gmt'] );
			$formats[]               = '%s';
		}

		if ( ! empty( $data['last_reviewed_gmt'] ) ) {
			$row['last_reviewed_gmt'] = sanitize_text_field( $data['last_reviewed_gmt'] );
			$formats[]                = '%s';
		}

		// Insert the item row.
		$result = $this->db->insert( $this->items_table(), $row, $formats );

		if ( false === $result ) {
			return new \WP_Error(
				'aicx_insert_failed',
				__( 'Failed to insert context item.', 'ai-context-registry' ),
				[ 'db_error' => $this->db->last_error ]
			);
		}

		$item_id = (int) $this->db->insert_id;

		// Persist facet rows.
		$facet_result = $this->replace_facets( $item_id, $data );
		if ( is_wp_error( $facet_result ) ) {
			// Roll back the item insert to avoid orphaned row without facets.
			$this->db->delete( $this->items_table(), [ 'id' => $item_id ], [ '%d' ] );
			return $facet_result;
		}

		return $item_id;
	}

	// =========================================================================
	// Update.
	// =========================================================================

	/**
	 * Update an existing context item.
	 *
	 * @param int   $id   Item ID.
	 * @param array $data Fields to update.
	 * @return bool|\WP_Error True on success, or WP_Error.
	 */
	public function update( int $id, array $data ): bool|\WP_Error {
		$data = $this->normalize_write_facet_args( $data );

		$existing = $this->get_raw( $id );

		if ( null === $existing ) {
			return new \WP_Error(
				'aicx_not_found',
				__( 'Context item not found.', 'ai-context-registry' )
			);
		}

		$now     = gmdate( 'Y-m-d H:i:s' );
		$updates = [];
		$formats = [];

		// Content fields — recompute hashes and token estimates when changed.
		$content_changed = false;

		if ( isset( $data['title'] ) ) {
			$updates['title'] = sanitize_text_field( $data['title'] );
			$formats[]        = '%s';
		}

		if ( isset( $data['content_raw'] ) ) {
			$updates['content_raw']        = $this->normalize_content( $data['content_raw'] );
			$updates['token_estimate_raw'] = $this->estimate_tokens( $updates['content_raw'] );
			$updates['canonical_hash']     = hash( 'sha256', $updates['content_raw'] );
			$formats[]                     = '%s';
			$formats[]                     = '%d';
			$formats[]                     = '%s';
			$content_changed               = true;

			// Re-check duplicate detection.
			$dup = $this->get_by_hash( $updates['canonical_hash'] );
			if ( null !== $dup && (int) $dup['id'] !== $id ) {
				$updates['duplicate_of_id'] = (int) $dup['id'];
				$formats[]                  = '%d';
			}
		}

		if ( isset( $data['content_summary'] ) ) {
			$updates['content_summary']        = $this->normalize_content( $data['content_summary'] );
			$updates['token_estimate_summary'] = $this->estimate_tokens( $updates['content_summary'] );
			$formats[]                         = '%s';
			$formats[]                         = '%d';
		}

		if ( isset( $data['content_compact'] ) ) {
			$updates['content_compact']        = $this->normalize_content( $data['content_compact'] );
			$updates['token_estimate_compact'] = $this->estimate_tokens( $updates['content_compact'] );
			$formats[]                         = '%s';
			$formats[]                         = '%d';
		}

		// Source identity — recompute source_uid when either changes.
		$source_type = $data['source_type'] ?? $existing->source_type;
		$source_ref  = $data['source_ref'] ?? $existing->source_ref;
		$source_identity_changed = isset( $data['source_type'] ) || isset( $data['source_ref'] );

		if ( $source_identity_changed ) {
			$updates['source_type'] = sanitize_text_field( $source_type );
			$updates['source_ref']  = sanitize_text_field( $source_ref );
			$formats[]              = '%s';
			$formats[]              = '%s';
			// source_uid is handled separately below because $wpdb->update() cannot set NULL.
		}

		if ( isset( $data['source_checksum'] ) ) {
			$updates['source_checksum'] = sanitize_text_field( $data['source_checksum'] );
			$formats[]                  = '%s';
		} elseif ( $content_changed && '' !== $source_type ) {
			$updates['source_checksum'] = hash( 'sha256', $updates['content_raw'] );
			$formats[]                  = '%s';
		}

		// Enum fields.
		if ( isset( $data['status'] ) ) {
			$updates['status'] = $this->validate_enum( $data['status'], self::VALID_STATUSES, $existing->status );
			$formats[]         = '%s';
		}

		if ( isset( $data['freshness_class'] ) ) {
			$updates['freshness_class'] = $this->validate_enum( $data['freshness_class'], self::VALID_FRESHNESS, $existing->freshness_class );
			$formats[]                  = '%s';
		}

		if ( isset( $data['sensitivity'] ) ) {
			$updates['sensitivity'] = $this->validate_enum( $data['sensitivity'], self::VALID_SENSITIVITY, $existing->sensitivity );
			$formats[]              = '%s';
		}

		// Numeric fields.
		if ( isset( $data['manual_priority'] ) ) {
			$updates['manual_priority'] = $this->clamp_int( (int) $data['manual_priority'], 1, 10 );
			$formats[]                  = '%d';
		}

		if ( isset( $data['usefulness_score'] ) ) {
			$updates['usefulness_score'] = (float) $data['usefulness_score'];
			$formats[]                   = '%f';
		}

		// Timestamp fields — review_after_gmt is nullable, handle like source_uid.
		if ( array_key_exists( 'review_after_gmt', $data ) && null === $data['review_after_gmt'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->db->query(
				$this->db->prepare(
					"UPDATE {$this->items_table()} SET review_after_gmt = NULL WHERE id = %d",
					$id
				)
			);
		} elseif ( isset( $data['review_after_gmt'] ) ) {
			$updates['review_after_gmt'] = sanitize_text_field( $data['review_after_gmt'] );
			$formats[]                   = '%s';
		}

		if ( isset( $data['last_reviewed_gmt'] ) ) {
			$updates['last_reviewed_gmt'] = sanitize_text_field( $data['last_reviewed_gmt'] );
			$formats[]                    = '%s';
		}

		// Always bump updated_gmt.
		$updates['updated_gmt'] = $now;
		$formats[]              = '%s';

		// Perform the update.
		if ( count( $updates ) > 0 ) {
			$result = $this->db->update(
				$this->items_table(),
				$updates,
				[ 'id' => $id ],
				$formats,
				[ '%d' ]
			);

			if ( false === $result ) {
				return new \WP_Error(
					'aicx_update_failed',
					__( 'Failed to update context item.', 'ai-context-registry' ),
					[ 'db_error' => $this->db->last_error ]
				);
			}
		}

		// Handle source_uid separately because $wpdb->update() cannot set NULL.
		if ( $source_identity_changed ) {
			$new_uid = $this->build_source_uid(
				sanitize_text_field( $source_type ),
				sanitize_text_field( $source_ref )
			);

			if ( null === $new_uid ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$uid_result = $this->db->query(
					$this->db->prepare(
						"UPDATE {$this->items_table()} SET source_uid = NULL WHERE id = %d",
						$id
					)
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$uid_result = $this->db->query(
					$this->db->prepare(
						"UPDATE {$this->items_table()} SET source_uid = %s WHERE id = %d",
						$new_uid,
						$id
					)
				);
			}

			if ( false === $uid_result ) {
				return new \WP_Error(
					'aicx_source_uid_update_failed',
					__( 'Failed to update source identity.', 'ai-context-registry' ),
					[ 'db_error' => $this->db->last_error ]
				);
			}
		}

		// Replace facets only for groups included in the payload.
		$facet_result = $this->replace_facets( $item_id = $id, $data, true );
		if ( is_wp_error( $facet_result ) ) {
			return $facet_result;
		}

		return true;
	}

	// =========================================================================
	// Upsert by source identity.
	// =========================================================================

	/**
	 * Create or update a context item by source identity.
	 *
	 * @param array $data Must include non-empty source_type and source_ref.
	 * @return int|\WP_Error The item ID on success, or WP_Error.
	 */
	public function upsert_by_source( array $data ): int|\WP_Error {
		if ( empty( $data['source_type'] ) || empty( $data['source_ref'] ) ) {
			return new \WP_Error(
				'aicx_missing_source',
				__( 'source_type and source_ref are required for upsert.', 'ai-context-registry' )
			);
		}

		$source_uid = $this->build_source_uid( $data['source_type'], $data['source_ref'] );
		$existing   = $this->get_by_source_uid( $source_uid );

		if ( null !== $existing ) {
			$result = $this->update( (int) $existing['id'], $data );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return (int) $existing['id'];
		}

		return $this->insert( $data );
	}

	// =========================================================================
	// Getters.
	// =========================================================================

	/**
	 * Get a context item by ID with rehydrated facets.
	 */
	public function get( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT * FROM {$this->items_table()} WHERE id = %d",
				$id
			)
		);

		if ( null === $row ) {
			return null;
		}

		return $this->hydrate_row( $row );
	}

	/**
	 * Get a context item by source_uid with rehydrated facets.
	 */
	public function get_by_source_uid( string $source_uid ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT * FROM {$this->items_table()} WHERE source_uid = %s",
				$source_uid
			)
		);

		if ( null === $row ) {
			return null;
		}

		return $this->hydrate_row( $row );
	}

	/**
	 * Get a context item by source_type and source_ref.
	 */
	public function get_by_source( string $source_type, string $source_ref ): ?array {
		$source_uid = $this->build_source_uid( $source_type, $source_ref );

		if ( null === $source_uid ) {
			return null;
		}

		return $this->get_by_source_uid( $source_uid );
	}

	/**
	 * Get the first context item matching a canonical_hash.
	 */
	public function get_by_hash( string $canonical_hash ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT * FROM {$this->items_table()} WHERE canonical_hash = %s LIMIT 1",
				$canonical_hash
			)
		);

		if ( null === $row ) {
			return null;
		}

		return $this->hydrate_row( $row );
	}

	// =========================================================================
	// Query and Count.
	// =========================================================================

	/**
	 * Query context items with filters, facet joins, pagination, and sorting.
	 *
	 * Supported $args keys:
	 *   status, source_type, freshness_class, sensitivity — exact match
	 *   review_due     — bool, true = review_after_gmt <= NOW()
	 *   task_type      — string or array, matched via facet join
	 *   domains        — string or array, matched via facet join
	 *   audiences      — string or array, matched via facet join
	 *   search         — text search on title
	 *   orderby        — column key (default: created_gmt)
	 *   order          — ASC or DESC (default: DESC)
	 *   per_page       — int (default: 20, max 100)
	 *   page           — int (default: 1)
	 *   exclude_duplicates — bool, true = exclude items with duplicate_of_id set
	 *
	 * @return array Array of hydrated item arrays.
	 */
	public function query( array $args = [] ): array {
		$sql_parts = $this->build_query_sql( $args );

		// Pagination.
		$per_page = $this->clamp_int( (int) ( $args['per_page'] ?? 20 ), 1, 100 );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		// Sorting.
		$orderby_key = $args['orderby'] ?? 'created_gmt';
		$orderby_col = self::SORTABLE_COLUMNS[ $orderby_key ] ?? 'i.created_gmt';
		$order       = strtoupper( $args['order'] ?? 'DESC' );
		$order       = in_array( $order, [ 'ASC', 'DESC' ], true ) ? $order : 'DESC';

		$sql = "SELECT DISTINCT i.* FROM {$this->items_table()} i"
			. $sql_parts['joins']
			. $sql_parts['where']
			. " ORDER BY {$orderby_col} {$order}"
			. $this->db->prepare( ' LIMIT %d OFFSET %d', $per_page, $offset );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->db->get_results( $sql );

		if ( empty( $rows ) ) {
			return [];
		}

		return array_map( [ $this, 'hydrate_row' ], $rows );
	}

	/**
	 * Count context items matching filters.
	 *
	 * Accepts the same filter args as query() (pagination/sort are ignored).
	 */
	public function count( array $args = [] ): int {
		$sql_parts = $this->build_query_sql( $args );

		$sql = "SELECT COUNT( DISTINCT i.id ) FROM {$this->items_table()} i"
			. $sql_parts['joins']
			. $sql_parts['where'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->db->get_var( $sql );
	}

	// =========================================================================
	// Status management.
	// =========================================================================

	/**
	 * Change the status of a context item.
	 *
	 * @param int    $id     Item ID.
	 * @param string $status New status (active, needs_review, archived).
	 * @return bool|\WP_Error True on success, or WP_Error.
	 */
	public function change_status( int $id, string $status ): bool|\WP_Error {
		if ( ! in_array( $status, self::VALID_STATUSES, true ) ) {
			return new \WP_Error(
				'aicx_invalid_status',
				sprintf(
					/* translators: %s: The invalid status string */
					__( 'Invalid status: %s', 'ai-context-registry' ),
					$status
				)
			);
		}

		$existing = $this->get_raw( $id );
		if ( null === $existing ) {
			return new \WP_Error(
				'aicx_not_found',
				__( 'Context item not found.', 'ai-context-registry' )
			);
		}

		$result = $this->db->update(
			$this->items_table(),
			[
				'status'      => $status,
				'updated_gmt' => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $result ) {
			return new \WP_Error(
				'aicx_status_update_failed',
				__( 'Failed to update item status.', 'ai-context-registry' ),
				[ 'db_error' => $this->db->last_error ]
			);
		}

		return true;
	}

	/**
	 * Archive a context item.
	 *
	 * @param int $id Item ID.
	 * @return bool|\WP_Error True on success, or WP_Error.
	 */
	public function archive( int $id ): bool|\WP_Error {
		return $this->change_status( $id, 'archived' );
	}

	// =========================================================================
	// Delete.
	// =========================================================================

	/**
	 * Hard delete a context item and all plugin-owned dependent rows.
	 *
	 * Removes: item row, facet rows, usage rows, review rows.
	 * Reserved for admin destructive actions and uninstall-related cleanup.
	 *
	 * @param int $id Item ID.
	 * @return bool|\WP_Error True on success, or WP_Error.
	 */
	public function delete( int $id ): bool|\WP_Error {
		$existing = $this->get_raw( $id );
		if ( null === $existing ) {
			return new \WP_Error(
				'aicx_not_found',
				__( 'Context item not found.', 'ai-context-registry' )
			);
		}

		// Delete dependent rows first (facets, usage, reviews).
		$this->db->delete( $this->facets_table(), [ 'item_id' => $id ], [ '%d' ] );
		$this->db->delete( $this->usage_table(), [ 'item_id' => $id ], [ '%d' ] );
		$this->db->delete( $this->reviews_table(), [ 'item_id' => $id ], [ '%d' ] );

		// Delete the item row.
		$result = $this->db->delete( $this->items_table(), [ 'id' => $id ], [ '%d' ] );

		if ( false === $result ) {
			return new \WP_Error(
				'aicx_delete_failed',
				__( 'Failed to delete context item.', 'ai-context-registry' ),
				[ 'db_error' => $this->db->last_error ]
			);
		}

		return true;
	}

	// =========================================================================
	// Private helpers.
	// =========================================================================

	/**
	 * Get a raw database row by ID (without facet rehydration).
	 */
	private function get_raw( int $id ): ?object {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return $this->db->get_row(
			$this->db->prepare(
				"SELECT * FROM {$this->items_table()} WHERE id = %d",
				$id
			)
		);
	}

	/**
	 * Hydrate a raw database row object into an array with rehydrated facets.
	 */
	private function hydrate_row( object $row ): array {
		$item = (array) $row;

		// Cast numeric fields.
		$item['id']                      = (int) $item['id'];
		$item['manual_priority']         = (int) $item['manual_priority'];
		$item['usefulness_score']        = (float) $item['usefulness_score'];
		$item['usage_count']             = (int) $item['usage_count'];
		$item['positive_feedback_count'] = (int) $item['positive_feedback_count'];
		$item['negative_feedback_count'] = (int) $item['negative_feedback_count'];
		$item['token_estimate_raw']      = (int) $item['token_estimate_raw'];
		$item['token_estimate_summary']  = (int) $item['token_estimate_summary'];
		$item['token_estimate_compact']  = (int) $item['token_estimate_compact'];
		$item['duplicate_of_id']         = isset( $item['duplicate_of_id'] ) ? (int) $item['duplicate_of_id'] : null;

		// Rehydrate facets.
		$facets = $this->get_facets( $item['id'] );
		$item['task_types'] = $facets['task_type'] ?? [];
		$item['domains']    = $facets['domain'] ?? [];
		$item['audiences']  = $facets['audience'] ?? [];

		return $item;
	}

	/**
	 * Get all facets for an item, grouped by facet_type.
	 *
	 * @return array<string, string[]>
	 */
	private function get_facets( int $item_id ): array {
		$facets = $this->get_facets_for_items( [ $item_id ] );

		return $facets[ $item_id ] ?? [];
	}

	/**
	 * Get all facets for a set of items, grouped by item ID then facet type.
	 *
	 * @param int[] $item_ids Item IDs.
	 * @return array<int, array<string, string[]>>
	 */
	public function get_facets_for_items( array $item_ids ): array {
		$item_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $item_ids ),
					static fn( int $id ): bool => $id > 0
				)
			)
		);

		if ( empty( $item_ids ) ) {
			return [];
		}

		$placeholders = implode( ', ', array_fill( 0, count( $item_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT item_id, facet_type, facet_value
				FROM {$this->facets_table()}
				WHERE item_id IN ({$placeholders})",
				...$item_ids
			)
		);

		$grouped = [];
		foreach ( $rows as $row ) {
			$item_id = (int) $row->item_id;
			$grouped[ $item_id ][ $row->facet_type ][] = $row->facet_value;
		}

		return $grouped;
	}

	/**
	 * Replace facet rows for an item.
	 *
	 * @param int   $item_id       The item ID.
	 * @param array $data          Data array potentially containing task_types, domains, audiences.
	 * @param bool  $selective     If true, only replace facet groups present in $data.
	 *                             If false (insert mode), write all groups from $data.
	 * @return true|\WP_Error
	 */
	private function replace_facets( int $item_id, array $data, bool $selective = false ): true|\WP_Error {
		$now = gmdate( 'Y-m-d H:i:s' );

		foreach ( self::FACET_KEY_MAP as $data_key => $facet_type ) {
			// In selective mode (update), skip groups not in the payload.
			if ( $selective && ! array_key_exists( $data_key, $data ) ) {
				continue;
			}

			$values = isset( $data[ $data_key ] ) && is_array( $data[ $data_key ] )
				? $this->normalize_facet_values( $data[ $data_key ] )
				: [];

			// Delete existing facets for this group.
			$deleted = $this->db->delete(
				$this->facets_table(),
				[
					'item_id'    => $item_id,
					'facet_type' => $facet_type,
				],
				[ '%d', '%s' ]
			);

			if ( false === $deleted ) {
				return new \WP_Error(
					'aicx_facet_delete_failed',
					sprintf(
						/* translators: %s: facet type */
						__( 'Failed to clear %s facets.', 'ai-context-registry' ),
						$facet_type
					),
					[ 'db_error' => $this->db->last_error ]
				);
			}

			// Insert new facet rows.
			foreach ( $values as $value ) {
				$inserted = $this->db->insert(
					$this->facets_table(),
					[
						'item_id'     => $item_id,
						'facet_type'  => $facet_type,
						'facet_value' => $value,
						'created_gmt' => $now,
					],
					[ '%d', '%s', '%s', '%s' ]
				);

				if ( false === $inserted ) {
					return new \WP_Error(
						'aicx_facet_insert_failed',
						sprintf(
							/* translators: 1: facet type, 2: facet value */
							__( 'Failed to insert %1$s facet: %2$s', 'ai-context-registry' ),
							$facet_type,
							$value
						),
						[ 'db_error' => $this->db->last_error ]
					);
				}
			}
		}

		return true;
	}

	/**
	 * Build the shared JOIN and WHERE clauses for query() and count().
	 *
	 * @return array{joins: string, where: string}
	 */
	private function build_query_sql( array $args ): array {
		$joins  = '';
		$wheres = [];

		// --- Scalar column filters ------------------------------------------------

		if ( ! empty( $args['status'] ) ) {
			$wheres[] = $this->db->prepare( 'i.status = %s', $args['status'] );
		}

		if ( ! empty( $args['source_type'] ) ) {
			$wheres[] = $this->db->prepare( 'i.source_type = %s', $args['source_type'] );
		}

		if ( ! empty( $args['freshness_class'] ) ) {
			$wheres[] = $this->db->prepare( 'i.freshness_class = %s', $args['freshness_class'] );
		}

		if ( ! empty( $args['sensitivity'] ) ) {
			$wheres[] = $this->db->prepare( 'i.sensitivity = %s', $args['sensitivity'] );
		}

		if ( ! empty( $args['review_due'] ) ) {
			$wheres[] = $this->db->prepare(
				'i.review_after_gmt IS NOT NULL AND i.review_after_gmt <= %s',
				gmdate( 'Y-m-d H:i:s' )
			);
		}

		if ( ! empty( $args['exclude_duplicates'] ) ) {
			$wheres[] = 'i.duplicate_of_id IS NULL';
		}

		// --- Text search on title -------------------------------------------------

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $this->db->esc_like( $args['search'] ) . '%';
			$wheres[] = $this->db->prepare( 'i.title LIKE %s', $like );
		}

		// --- Facet joins ----------------------------------------------------------

		$facet_filters = [
			'task_type' => $args['task_type'] ?? null,
			'domain'    => $args['domains'] ?? null,
			'audience'  => $args['audiences'] ?? null,
		];

		foreach ( $facet_filters as $facet_type => $filter_value ) {
			if ( null === $filter_value ) {
				continue;
			}

			$values = is_array( $filter_value ) ? $filter_value : [ $filter_value ];
			$values = $this->normalize_facet_values( $values );

			if ( empty( $values ) ) {
				continue;
			}

			$alias        = 'f_' . $facet_type;
			$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );

			// Build prepared IN clause.
			$in_clause = $this->db->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$placeholders,
				...$values
			);

			$joins .= " INNER JOIN {$this->facets_table()} {$alias}"
				. " ON i.id = {$alias}.item_id"
				. " AND {$alias}.facet_type = " . $this->db->prepare( '%s', $facet_type )
				. " AND {$alias}.facet_value IN ({$in_clause})";
		}

		// --- Assemble WHERE -------------------------------------------------------

		$where = '';
		if ( ! empty( $wheres ) ) {
			$where = ' WHERE ' . implode( ' AND ', $wheres );
		}

		return [
			'joins' => $joins,
			'where' => $where,
		];
	}

	/**
	 * Validate a value against an allowed list, returning the default if invalid.
	 */
	private function validate_enum( string $value, array $allowed, string $default ): string {
		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	/**
	 * Clamp an integer to a min/max range.
	 */
	private function clamp_int( int $value, int $min, int $max ): int {
		return max( $min, min( $max, $value ) );
	}
}
