<?php
/**
 * Public PHP API for AI Context Registry.
 *
 * All functions use the `aicx_` prefix and are guarded with function_exists()
 * so third-party plugins can safely call them without hard dependencies:
 *
 *     if ( function_exists( 'aicx_upsert_context' ) ) {
 *         aicx_upsert_context( $payload );
 *     }
 *
 * Functions become available after `plugins_loaded` fires. They are thin
 * wrappers over the internal service classes — complex logic lives in
 * Repository, Retriever, Usage_Logger, and Review_Engine.
 *
 * @package AI_Context_Registry
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'aicx_register_context' ) ) {
	/**
	 * Register a new context item.
	 *
	 * @param array $args {
	 *     Item data. At minimum `title` and `content_raw` are required.
	 *
	 *     @type string   $title             Item title.
	 *     @type string   $content_raw       Full raw content.
	 *     @type string   $content_summary   Optional summary.
	 *     @type string   $content_compact   Optional compact representation.
	 *     @type string   $source_type       Source type identifier (e.g. 'post', 'product').
	 *     @type string   $source_ref        Source reference (e.g. post ID, URL).
	 *     @type string   $freshness_class   'evergreen' or 'time_sensitive'. Default 'evergreen'.
	 *     @type string   $sensitivity       'public', 'internal', or 'restricted'. Default 'public'.
	 *     @type string   $status            'active', 'needs_review', or 'archived'. Default 'active'.
	 *     @type int      $manual_priority   1–10. Default 5.
	 *     @type string[] $task_types        Task type facet values.
	 *     @type string[] $domains           Domain facet values.
	 *     @type string[] $audiences         Audience facet values.
	 * }
	 * @return int|WP_Error Item ID on success, WP_Error on failure.
	 */
	function aicx_register_context( array $args ): int|WP_Error {
		$plugin = \AICX\Plugin::instance();

		if ( ! $plugin ) {
			return new WP_Error(
				'aicx_not_initialized',
				__( 'AI Context Registry has not finished initializing.', 'ai-context-registry' )
			);
		}

		$result = $plugin->get_repository()->insert( $args );

		if ( ! is_wp_error( $result ) ) {
			/**
			 * Fires after a context item is registered.
			 *
			 * @param int   $item_id The new item ID.
			 * @param array $args    The arguments passed to aicx_register_context().
			 */
			do_action( 'aicx_context_registered', $result, $args );
		}

		return $result;
	}
}

if ( ! function_exists( 'aicx_upsert_context' ) ) {
	/**
	 * Create or update a context item by source identity.
	 *
	 * This is the preferred ingestion path for adapters and plugins that
	 * have a stable source_type + source_ref. Repeated calls with the same
	 * source identity update the existing item rather than creating duplicates.
	 *
	 * @param array $args {
	 *     Item data. `source_type`, `source_ref`, `title`, and `content_raw` are required.
	 *
	 *     @type string   $source_type       Required. Source type identifier.
	 *     @type string   $source_ref        Required. Source reference.
	 *     @type string   $title             Item title.
	 *     @type string   $content_raw       Full raw content.
	 *     @type string   $content_summary   Optional summary.
	 *     @type string   $content_compact   Optional compact representation.
	 *     @type string   $freshness_class   'evergreen' or 'time_sensitive'. Default 'evergreen'.
	 *     @type string   $sensitivity       'public', 'internal', or 'restricted'. Default 'public'.
	 *     @type string   $status            'active', 'needs_review', or 'archived'. Default 'active'.
	 *     @type int      $manual_priority   1–10. Default 5.
	 *     @type string[] $task_types        Task type facet values.
	 *     @type string[] $domains           Domain facet values.
	 *     @type string[] $audiences         Audience facet values.
	 * }
	 * @return int|WP_Error Item ID on success, WP_Error on failure.
	 */
	function aicx_upsert_context( array $args ): int|WP_Error {
		$plugin = \AICX\Plugin::instance();

		if ( ! $plugin ) {
			return new WP_Error(
				'aicx_not_initialized',
				__( 'AI Context Registry has not finished initializing.', 'ai-context-registry' )
			);
		}

		if ( empty( $args['source_type'] ) || empty( $args['source_ref'] ) ) {
			return new WP_Error(
				'aicx_missing_source_identity',
				__( 'aicx_upsert_context() requires both source_type and source_ref.', 'ai-context-registry' )
			);
		}

		$result = $plugin->get_repository()->upsert_by_source( $args );

		if ( ! is_wp_error( $result ) ) {
			/**
			 * Fires after a context item is upserted.
			 *
			 * @param int   $item_id The item ID (new or existing).
			 * @param array $args    The arguments passed to aicx_upsert_context().
			 */
			do_action( 'aicx_context_upserted', $result, $args );
		}

		return $result;
	}
}

if ( ! function_exists( 'aicx_update_context' ) ) {
	/**
	 * Update an existing context item by ID.
	 *
	 * @param int   $id   Item ID.
	 * @param array $args Fields to update. Same shape as aicx_register_context() args.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	function aicx_update_context( int $id, array $args ): bool|WP_Error {
		$plugin = \AICX\Plugin::instance();

		if ( ! $plugin ) {
			return new WP_Error(
				'aicx_not_initialized',
				__( 'AI Context Registry has not finished initializing.', 'ai-context-registry' )
			);
		}

		$result = $plugin->get_repository()->update( $id, $args );

		if ( ! is_wp_error( $result ) ) {
			/**
			 * Fires after a context item is updated.
			 *
			 * @param int   $item_id The item ID.
			 * @param array $args    The arguments passed to aicx_update_context().
			 */
			do_action( 'aicx_context_updated', $id, $args );
		}

		return $result;
	}
}

if ( ! function_exists( 'aicx_find_context' ) ) {
	/**
	 * Retrieve ranked context items within a token budget.
	 *
	 * @param array $args {
	 *     Retrieval parameters.
	 *
	 *     @type string   $task_type     Task type filter.
	 *     @type string[] $domains       Domain facet filters.
	 *     @type string[] $audiences     Audience facet filters.
	 *     @type string   $query         Free-text search term.
	 *     @type int      $max_items     Maximum number of items to return.
	 *     @type int      $token_budget  Token budget ceiling.
	 *     @type string   $content_depth One of 'compact', 'summary', 'raw', 'adaptive'.
	 * }
	 * @return array Ranked context items. Empty array if plugin is not ready.
	 */
	function aicx_find_context( array $args = [] ): array {
		$plugin = \AICX\Plugin::instance();

		if ( ! $plugin ) {
			return [];
		}

		return $plugin->get_retriever()->retrieve( $args );
	}
}

if ( ! function_exists( 'aicx_record_usage' ) ) {
	/**
	 * Record a usage feedback event for a context item.
	 *
	 * Accepts either a single event payload (with `item_id` at top level)
	 * or a batch payload (with an `events` array of individual payloads).
	 *
	 * @param array $args {
	 *     Single event data or batch wrapper.
	 *
	 *     @type int    $item_id             Required. The context item ID.
	 *     @type string $consumer_plugin     Required. Slug of the consuming plugin.
	 *     @type string $consumer_feature    Optional. Feature within the consumer.
	 *     @type string $task_type           Optional. Task type context.
	 *     @type string $query               Optional. Raw query — stored as fingerprint only.
	 *     @type bool   $was_selected        Optional. Item was selected by user.
	 *     @type bool   $was_expanded        Optional. Item was expanded for detail.
	 *     @type bool   $was_used_in_prompt  Optional. Item was injected into a prompt.
	 *     @type bool   $output_accepted     Optional. AI output was accepted.
	 *     @type string $human_feedback      Optional. 'up', 'down', or 'dismissed'.
	 *     @type string $edit_distance_bucket Optional. 'none', 'light', 'moderate', or 'heavy'.
	 *     @type array  $events              Optional. Array of single-event payloads for batch.
	 * }
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	function aicx_record_usage( array $args ): bool|WP_Error {
		$plugin = \AICX\Plugin::instance();

		if ( ! $plugin ) {
			return new WP_Error(
				'aicx_not_initialized',
				__( 'AI Context Registry has not finished initializing.', 'ai-context-registry' )
			);
		}

		$result = $plugin->get_usage_logger()->log( $args );

		if ( true === $result ) {
			/**
			 * Fires after one or more usage events are recorded successfully.
			 *
			 * @param array $args The arguments passed to aicx_record_usage().
			 */
			do_action( 'aicx_usage_recorded', $args );
		}

		return $result;
	}
}

if ( ! function_exists( 'aicx_get_review_queue' ) ) {
	/**
	 * Fetch items from the review queue.
	 *
	 * @param array $args Query filters for the review queue.
	 * @return array Review queue items. Empty array if plugin is not ready.
	 */
	function aicx_get_review_queue( array $args = [] ): array {
		$plugin = \AICX\Plugin::instance();

		if ( ! $plugin ) {
			return [];
		}

		return $plugin->get_review_engine()->get_queue( $args );
	}
}
