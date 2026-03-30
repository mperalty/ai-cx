<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API controller for AI Context Registry.
 *
 * Exposes three endpoints under the `aicx/v1` namespace:
 *
 *   POST /aicx/v1/context   - Create or upsert a context item.
 *   POST /aicx/v1/retrieve  - Retrieve ranked context items under a token budget.
 *   POST /aicx/v1/usage     - Record usage feedback (single or batch).
 *
 * All routes require authentication. No anonymous retrieval route exists in v1.
 *
 * Authentication (T-6.7):
 *   Browser clients  - Standard cookie auth with X-WP-Nonce header (action `wp_rest`).
 *                       Use wp_create_nonce('wp_rest') and pass via X-WP-Nonce header
 *                       or _wpnonce query/body parameter.
 *   Machine clients  - Application Passwords (RFC 7617 Basic auth), available since WP 5.6.
 *                       Generate credentials under Users > Profile > Application Passwords.
 *   No custom auth mechanism is invented for v1.
 */
class REST_Controller extends \WP_REST_Controller {

	protected $namespace = 'aicx/v1';

	private Repository $repository;
	private Retriever $retriever;
	private Usage_Logger $usage_logger;

	/**
	 * @param Repository   $repository   Item repository for lookups.
	 * @param Retriever    $retriever    Context retrieval pipeline.
	 * @param Usage_Logger $usage_logger Usage event logger.
	 */
	public function __construct( Repository $repository, Retriever $retriever, Usage_Logger $usage_logger ) {
		$this->repository   = $repository;
		$this->retriever    = $retriever;
		$this->usage_logger = $usage_logger;
	}

	/**
	 * Register WordPress hooks for REST routes.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register all REST routes for the plugin.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/context',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_context' ],
					'permission_callback' => [ $this, 'create_context_permissions_check' ],
					'args'                => $this->get_create_context_args(),
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/retrieve',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'retrieve_context' ],
					'permission_callback' => [ $this, 'retrieve_context_permissions_check' ],
					'args'                => $this->get_retrieve_context_args(),
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/usage',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'record_usage' ],
					'permission_callback' => [ $this, 'record_usage_permissions_check' ],
					'args'                => $this->get_record_usage_args(),
				],
			]
		);
	}

	// =========================================================================
	// Permission callbacks.
	// =========================================================================

	/**
	 * Permission check for creating/upserting context items.
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return true|\WP_Error True if allowed, WP_Error otherwise.
	 */
	public function create_context_permissions_check( \WP_REST_Request $request ): true|\WP_Error {
		if ( ! current_user_can( 'edit_ai_context' ) ) {
			return new \WP_Error(
				'aicx_forbidden',
				__( 'You do not have permission to create context items.', 'ai-context-registry' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	/**
	 * Permission check for retrieving context items.
	 *
	 * Restricted-sensitivity access is determined server-side by the retriever
	 * based on whether the caller also holds `read_ai_context_restricted`.
	 * A client-provided restricted flag is never trusted.
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return true|\WP_Error True if allowed, WP_Error otherwise.
	 */
	public function retrieve_context_permissions_check( \WP_REST_Request $request ): true|\WP_Error {
		if ( ! current_user_can( 'read_ai_context_internal' ) ) {
			return new \WP_Error(
				'aicx_forbidden',
				__( 'You do not have permission to retrieve context.', 'ai-context-registry' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	/**
	 * Permission check for recording usage events.
	 *
	 * Any authenticated user or machine client (via Application Passwords)
	 * may record usage. No specific capability beyond authentication is required.
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return true|\WP_Error True if allowed, WP_Error otherwise.
	 */
	public function record_usage_permissions_check( \WP_REST_Request $request ): true|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'aicx_forbidden',
				__( 'You must be authenticated to record usage.', 'ai-context-registry' ),
				[ 'status' => 401 ]
			);
		}

		return true;
	}

	// =========================================================================
	// Route callbacks.
	// =========================================================================

	/**
	 * Handle POST /aicx/v1/context — create or upsert a context item.
	 *
	 * When `upsert` is true and source identity (source_type + source_ref) is present,
	 * delegates to aicx_upsert_context() and returns 200 if the item already existed.
	 * Otherwise delegates to aicx_register_context() and returns 201.
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error Response on success, WP_Error on failure.
	 */
	public function create_context( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$params = $request->get_params();
		$required_check = $this->validate_required_context_fields( $params );
		if ( is_wp_error( $required_check ) ) {
			return $required_check;
		}

		$upsert = ! empty( $params['upsert'] );
		$args   = $this->build_context_args( $params );

		if ( $upsert && ! empty( $params['source_type'] ) && ! empty( $params['source_ref'] ) ) {
			$args['source_type'] = $params['source_type'];
			$args['source_ref']  = $params['source_ref'];

			// Determine whether this is an update or a new insert for status code.
			$source_uid = $this->repository->build_source_uid( $params['source_type'], $params['source_ref'] );
			$existing   = $source_uid ? $this->repository->get_by_source_uid( $source_uid ) : null;

			$result = aicx_upsert_context( $args );

			if ( is_wp_error( $result ) ) {
				return $this->add_error_status( $result );
			}

			$item   = $this->repository->get( $result );
			$status = null !== $existing ? 200 : 201;

			return new \WP_REST_Response( $this->prepare_context_response( $item ), $status );
		}

		// Standard create path.
		$result = aicx_register_context( $args );

		if ( is_wp_error( $result ) ) {
			return $this->add_error_status( $result );
		}

		$item = $this->repository->get( $result );

		return new \WP_REST_Response( $this->prepare_context_response( $item ), 201 );
	}

	/**
	 * Handle POST /aicx/v1/retrieve — retrieve ranked context under a token budget.
	 *
	 * Restricted-sensitivity access is resolved server-side by the Retriever.
	 * Callers with `read_ai_context_restricted` may see restricted items;
	 * all others are capped at internal sensitivity.
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response Response with items and remaining budget.
	 */
	public function retrieve_context( \WP_REST_Request $request ): \WP_REST_Response {
		$args = [
			'task_type'     => $request->get_param( 'task_type' ) ?? '',
			'domains'       => $request->get_param( 'domains' ) ?? [],
			'audiences'     => $request->get_param( 'audiences' ) ?? [],
			'query'         => $request->get_param( 'query' ) ?? '',
			'max_items'     => $request->get_param( 'max_items' ) ?? 5,
			'token_budget'  => $request->get_param( 'token_budget' ) ?? 800,
			'content_depth' => $request->get_param( 'content_depth' ) ?? 'adaptive',
		];

		$result = aicx_find_context( $args );

		return rest_ensure_response( $result );
	}

	/**
	 * Handle POST /aicx/v1/usage — record usage feedback.
	 *
	 * Accepts either a single event payload (with `item_id` at top level)
	 * or a batch payload (with an `events` array of individual payloads).
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error Response on success, WP_Error on failure.
	 */
	public function record_usage( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$params = $request->get_params();

		if ( isset( $params['events'] ) && is_array( $params['events'] ) ) {
			$args = [ 'events' => $params['events'] ];
		} else {
			$required_check = $this->validate_required_usage_fields( $params );
			if ( is_wp_error( $required_check ) ) {
				return $required_check;
			}

			$args = $this->build_usage_args( $params );
		}

		$result = aicx_record_usage( $args );

		if ( is_wp_error( $result ) ) {
			return $this->add_error_status( $result );
		}

		return new \WP_REST_Response( [ 'success' => true ], 200 );
	}

	// =========================================================================
	// Argument schemas (T-6.5: Validation and Sanitization).
	// =========================================================================

	/**
	 * Define accepted args for POST /context.
	 *
	 * @return array Argument schema.
	 */
	private function get_create_context_args(): array {
		return $this->attach_schema_validation_callbacks(
			[
			'title'            => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Item title.', 'ai-context-registry' ),
			],
			'content_raw'      => [
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
				'description'       => __( 'Full raw content.', 'ai-context-registry' ),
			],
			'content_summary'  => [
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
				'description'       => __( 'Optional summary.', 'ai-context-registry' ),
			],
			'content_compact'  => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				'description'       => __( 'Optional compact representation.', 'ai-context-registry' ),
			],
			'source_type'      => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Source type identifier (e.g. post, product).', 'ai-context-registry' ),
			],
			'source_ref'       => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Source reference (e.g. post ID, URL).', 'ai-context-registry' ),
			],
			'task_types'       => [
				'type'              => 'array',
				'items'             => [ 'type' => 'string' ],
				'sanitize_callback' => [ $this, 'sanitize_string_array' ],
				'description'       => __( 'Task type facets.', 'ai-context-registry' ),
			],
			'domains'          => [
				'type'              => 'array',
				'items'             => [ 'type' => 'string' ],
				'sanitize_callback' => [ $this, 'sanitize_string_array' ],
				'description'       => __( 'Domain facets.', 'ai-context-registry' ),
			],
			'audiences'        => [
				'type'              => 'array',
				'items'             => [ 'type' => 'string' ],
				'sanitize_callback' => [ $this, 'sanitize_string_array' ],
				'description'       => __( 'Audience facets.', 'ai-context-registry' ),
			],
			'freshness_class'  => [
				'type'              => 'string',
				'enum'              => [ 'evergreen', 'time_sensitive' ],
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Content freshness classification.', 'ai-context-registry' ),
			],
			'sensitivity'      => [
				'type'              => 'string',
				'enum'              => [ 'public', 'internal', 'restricted' ],
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Content sensitivity level.', 'ai-context-registry' ),
			],
			'manual_priority'  => [
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 10,
				'description' => __( 'Manual priority ranking (1-10).', 'ai-context-registry' ),
			],
			'review_after_gmt' => [
				'type'              => 'string',
				'description'       => __( 'GMT datetime after which the item should be reviewed.', 'ai-context-registry' ),
				'validate_callback' => [ $this, 'validate_datetime' ],
				'sanitize_callback' => [ $this, 'sanitize_datetime' ],
			],
			'upsert'           => [
				'type'        => 'boolean',
				'default'     => false,
				'description' => __( 'When true with source identity, update existing or create new.', 'ai-context-registry' ),
			],
			]
		);
	}

	/**
	 * Define accepted args for POST /retrieve.
	 *
	 * @return array Argument schema.
	 */
	private function get_retrieve_context_args(): array {
		return $this->attach_schema_validation_callbacks(
			[
			'task_type'     => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Task type filter.', 'ai-context-registry' ),
			],
			'domains'       => [
				'type'              => 'array',
				'items'             => [ 'type' => 'string' ],
				'sanitize_callback' => [ $this, 'sanitize_string_array' ],
				'description'       => __( 'Domain facet filters.', 'ai-context-registry' ),
			],
			'audiences'     => [
				'type'              => 'array',
				'items'             => [ 'type' => 'string' ],
				'sanitize_callback' => [ $this, 'sanitize_string_array' ],
				'description'       => __( 'Audience facet filters.', 'ai-context-registry' ),
			],
			'query'         => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Free-text search term.', 'ai-context-registry' ),
			],
			'max_items'     => [
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 100,
				'default'     => 5,
				'description' => __( 'Maximum number of items to return.', 'ai-context-registry' ),
			],
			'token_budget'  => [
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 100000,
				'default'     => 800,
				'description' => __( 'Token budget ceiling.', 'ai-context-registry' ),
			],
			'content_depth' => [
				'type'              => 'string',
				'enum'              => [ 'compact', 'summary', 'raw', 'adaptive' ],
				'default'           => 'adaptive',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Content depth for returned items.', 'ai-context-registry' ),
			],
			]
		);
	}

	/**
	 * Define accepted args for POST /usage.
	 *
	 * Supports both single-event and batch payloads. When `events` is present,
	 * it takes precedence. Fields like item_id and consumer_plugin are not marked
	 * as `required` at the schema level because they are only required for single
	 * events (not batch). The REST controller handles those single-event required
	 * checks before delegating to the Usage_Logger.
	 *
	 * @return array Argument schema.
	 */
	private function get_record_usage_args(): array {
		return $this->attach_schema_validation_callbacks(
			[
			'item_id'              => [
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'Context item ID (required for single events).', 'ai-context-registry' ),
			],
			'consumer_plugin'      => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Slug of the consuming plugin (required for single events).', 'ai-context-registry' ),
			],
			'consumer_feature'     => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Feature within the consuming plugin.', 'ai-context-registry' ),
			],
			'task_type'            => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Task type context.', 'ai-context-registry' ),
			],
			'query'                => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Raw query text. Stored as SHA-256 fingerprint only, never raw.', 'ai-context-registry' ),
			],
			'was_selected'         => [
				'type'        => 'boolean',
				'description' => __( 'Whether the item was selected by the user.', 'ai-context-registry' ),
			],
			'was_expanded'         => [
				'type'        => 'boolean',
				'description' => __( 'Whether the item was expanded for detail.', 'ai-context-registry' ),
			],
			'was_used_in_prompt'   => [
				'type'        => 'boolean',
				'description' => __( 'Whether the item was injected into a prompt.', 'ai-context-registry' ),
			],
			'output_accepted'      => [
				'type'        => [ 'boolean', 'null' ],
				'description' => __( 'Whether the AI output was accepted. Null if unknown.', 'ai-context-registry' ),
			],
			'human_feedback'       => [
				'type'              => 'string',
				'enum'              => [ '', 'up', 'down', 'dismissed' ],
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Human feedback signal.', 'ai-context-registry' ),
			],
			'edit_distance_bucket' => [
				'type'              => 'string',
				'enum'              => [ '', 'none', 'light', 'moderate', 'heavy' ],
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'How much the output was edited.', 'ai-context-registry' ),
			],
			'events'               => [
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_usage_events' ],
				'description'       => __( 'Batch of usage events. Overrides single-event fields.', 'ai-context-registry' ),
				'items'             => [
					'type'       => 'object',
					'properties' => [
						'item_id'              => [ 'type' => 'integer', 'minimum' => 1 ],
						'consumer_plugin'      => [ 'type' => 'string' ],
						'consumer_feature'     => [ 'type' => 'string' ],
						'task_type'            => [ 'type' => 'string' ],
						'query'                => [ 'type' => 'string' ],
						'was_selected'         => [ 'type' => 'boolean' ],
						'was_expanded'         => [ 'type' => 'boolean' ],
						'was_used_in_prompt'   => [ 'type' => 'boolean' ],
						'output_accepted'      => [ 'type' => [ 'boolean', 'null' ] ],
						'human_feedback'       => [ 'type' => 'string', 'enum' => [ '', 'up', 'down', 'dismissed' ] ],
						'edit_distance_bucket' => [ 'type' => 'string', 'enum' => [ '', 'none', 'light', 'moderate', 'heavy' ] ],
					],
				],
			],
			]
		);
	}

	// =========================================================================
	// Argument builders.
	// =========================================================================

	/**
	 * Build args array for the context PHP API from request params.
	 *
	 * @param array $params Sanitized request parameters.
	 * @return array Args suitable for aicx_register_context() or aicx_upsert_context().
	 */
	private function build_context_args( array $params ): array {
		$args = [];

		$fields = [
			'title', 'content_raw', 'content_summary', 'content_compact',
			'source_type', 'source_ref', 'freshness_class', 'sensitivity',
			'manual_priority', 'review_after_gmt',
		];

		foreach ( $fields as $field ) {
			if ( isset( $params[ $field ] ) ) {
				$args[ $field ] = $params[ $field ];
			}
		}

		// Facet arrays.
		foreach ( [ 'task_types', 'domains', 'audiences' ] as $field ) {
			if ( isset( $params[ $field ] ) ) {
				$args[ $field ] = $params[ $field ];
			}
		}

		return $args;
	}

	/**
	 * Build args array for a single usage event from request params.
	 *
	 * @param array $params Sanitized request parameters.
	 * @return array Args suitable for aicx_record_usage().
	 */
	private function build_usage_args( array $params ): array {
		$args = [];

		$fields = [
			'item_id', 'consumer_plugin', 'consumer_feature', 'task_type', 'query',
			'was_selected', 'was_expanded', 'was_used_in_prompt', 'output_accepted',
			'human_feedback', 'edit_distance_bucket',
		];

		foreach ( $fields as $field ) {
			if ( isset( $params[ $field ] ) ) {
				$args[ $field ] = $params[ $field ];
			}
		}

		return $args;
	}

	/**
	 * Add the phase-06 validation callback to all schema-backed args that do not
	 * already define a custom validator.
	 *
	 * @param array $args Route arg definitions.
	 * @return array
	 */
	private function attach_schema_validation_callbacks( array $args ): array {
		foreach ( $args as $key => $schema ) {
			if ( isset( $schema['validate_callback'] ) ) {
				continue;
			}

			$args[ $key ]['validate_callback'] = [ $this, 'validate_request_arg' ];
		}

		return $args;
	}

	// =========================================================================
	// Custom validation and sanitization callbacks.
	// =========================================================================

	/**
	 * Validate a request arg against its registered REST schema while translating
	 * core validation failures to the phase-06 REST error contract.
	 *
	 * @param mixed            $value   Request value.
	 * @param \WP_REST_Request $request Full request object.
	 * @param string           $param   Parameter name.
	 * @return true|\WP_Error
	 */
	public function validate_request_arg( mixed $value, \WP_REST_Request $request, string $param ): true|\WP_Error {
		$schema = $this->get_request_arg_schema( $request, $param );
		$result = rest_validate_value_from_schema( $value, $schema, $param );

		if ( true === $result ) {
			return true;
		}

		$message = is_wp_error( $result )
			? $result->get_error_message()
			: sprintf(
				/* translators: %s: parameter name */
				__( 'Invalid value for %s.', 'ai-context-registry' ),
				$param
			);

		return $this->invalid_param_error( $param, $message );
	}

	/**
	 * Validate a datetime string.
	 *
	 * Accepts ISO 8601 and MySQL datetime formats.
	 *
	 * @param string          $value   The datetime string.
	 * @param \WP_REST_Request $request Full request object.
	 * @param string          $param   Parameter name.
	 * @return true|\WP_Error True if valid, WP_Error otherwise.
	 */
	public function validate_datetime( mixed $value, \WP_REST_Request $request, string $param ): true|\WP_Error {
		if ( ! is_string( $value ) || false === strtotime( $value ) ) {
			return new \WP_Error(
				'aicx_invalid_param',
				/* translators: %s: parameter name */
				sprintf( __( 'Invalid datetime format for %s.', 'ai-context-registry' ), $param ),
				[ 'status' => 400 ]
			);
		}

		return true;
	}

	/**
	 * Sanitize a datetime string to MySQL format (Y-m-d H:i:s).
	 *
	 * @param mixed $value The datetime string (validated by validate_datetime first).
	 * @return string MySQL datetime string in GMT.
	 */
	public function sanitize_datetime( mixed $value ): string {
		return gmdate( 'Y-m-d H:i:s', strtotime( (string) $value ) );
	}

	/**
	 * Sanitize an array of text values.
	 *
	 * @param mixed $value Raw array value.
	 * @return array
	 */
	public function sanitize_string_array( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return [];
		}

		return array_values(
			array_map(
				static function ( mixed $item ): string {
					if ( ! is_scalar( $item ) && null !== $item ) {
						return '';
					}

					return sanitize_text_field( (string) $item );
				},
				$value
			)
		);
	}

	/**
	 * Sanitize a batch usage payload, including nested string fields.
	 *
	 * @param mixed $value Raw events value.
	 * @return array
	 */
	public function sanitize_usage_events( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return [];
		}

		$sanitized = [];

		foreach ( $value as $event ) {
			if ( ! is_array( $event ) ) {
				$sanitized[] = $event;
				continue;
			}

			$clean = [];

			if ( array_key_exists( 'item_id', $event ) ) {
				$clean['item_id'] = absint( $event['item_id'] );
			}

			foreach ( [ 'consumer_plugin', 'consumer_feature', 'task_type', 'query', 'human_feedback', 'edit_distance_bucket' ] as $field ) {
				if ( array_key_exists( $field, $event ) ) {
					if ( ! is_scalar( $event[ $field ] ) && null !== $event[ $field ] ) {
						$clean[ $field ] = '';
						continue;
					}

					$clean[ $field ] = sanitize_text_field( (string) $event[ $field ] );
				}
			}

			foreach ( [ 'was_selected', 'was_expanded', 'was_used_in_prompt' ] as $field ) {
				if ( array_key_exists( $field, $event ) ) {
					$clean[ $field ] = rest_sanitize_boolean( $event[ $field ] );
				}
			}

			if ( array_key_exists( 'output_accepted', $event ) ) {
				$clean['output_accepted'] = null === $event['output_accepted']
					? null
					: rest_sanitize_boolean( $event['output_accepted'] );
			}

			$sanitized[] = $clean;
		}

		return $sanitized;
	}

	/**
	 * Validate create payload required fields before delegating to persistence.
	 *
	 * @param array $params Sanitized request params.
	 * @return true|\WP_Error
	 */
	private function validate_required_context_fields( array $params ): true|\WP_Error {
		foreach ( [ 'title', 'content_raw' ] as $field ) {
			if ( ! array_key_exists( $field, $params ) || '' === trim( (string) $params[ $field ] ) ) {
				return $this->missing_required_error( $field );
			}
		}

		return true;
	}

	/**
	 * Validate single-event usage payload required fields before delegating to
	 * the usage logger.
	 *
	 * @param array $params Sanitized request params.
	 * @return true|\WP_Error
	 */
	private function validate_required_usage_fields( array $params ): true|\WP_Error {
		foreach ( [ 'item_id', 'consumer_plugin' ] as $field ) {
			if ( ! array_key_exists( $field, $params ) || '' === trim( (string) $params[ $field ] ) ) {
				return $this->missing_required_error( $field );
			}
		}

		return true;
	}

	/**
	 * Build a phase-06 missing-required error.
	 *
	 * @param string $param Parameter name.
	 * @return \WP_Error
	 */
	private function missing_required_error( string $param ): \WP_Error {
		return new \WP_Error(
			'aicx_missing_required',
			sprintf(
				/* translators: %s: parameter name */
				__( 'Missing required parameter: %s.', 'ai-context-registry' ),
				$param
			),
			[
				'status' => 400,
				'param'  => $param,
			]
		);
	}

	/**
	 * Build a phase-06 invalid-param error.
	 *
	 * @param string $param   Parameter name.
	 * @param string $message Error message.
	 * @return \WP_Error
	 */
	private function invalid_param_error( string $param, string $message ): \WP_Error {
		return new \WP_Error(
			'aicx_invalid_param',
			$message,
			[
				'status' => 400,
				'param'  => $param,
			]
		);
	}

	/**
	 * Extract the registered schema for a request arg.
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @param string           $param   Parameter name.
	 * @return array
	 */
	private function get_request_arg_schema( \WP_REST_Request $request, string $param ): array {
		$attributes = $request->get_attributes();
		$schema     = $attributes['args'][ $param ] ?? [];

		unset( $schema['description'], $schema['validate_callback'], $schema['sanitize_callback'] );

		return $schema;
	}

	// =========================================================================
	// Response helpers.
	// =========================================================================

	/**
	 * Prepare a context item for REST response.
	 *
	 * @param array|null $item Hydrated item array from the repository.
	 * @return array Response data.
	 */
	private function prepare_context_response( ?array $item ): array {
		if ( null === $item ) {
			return [];
		}

		return [
			'id'                     => $item['id'],
			'title'                  => $item['title'],
			'content_raw'            => $item['content_raw'],
			'content_summary'        => $item['content_summary'],
			'content_compact'        => $item['content_compact'],
			'source_type'            => $item['source_type'],
			'source_ref'             => $item['source_ref'],
			'source_uid'             => $item['source_uid'],
			'freshness_class'        => $item['freshness_class'],
			'sensitivity'            => $item['sensitivity'],
			'status'                 => $item['status'],
			'manual_priority'        => $item['manual_priority'],
			'usefulness_score'       => $item['usefulness_score'],
			'usage_count'            => $item['usage_count'],
			'token_estimate_raw'     => $item['token_estimate_raw'],
			'token_estimate_summary' => $item['token_estimate_summary'],
			'token_estimate_compact' => $item['token_estimate_compact'],
			'task_types'             => $item['task_types'],
			'domains'                => $item['domains'],
			'audiences'              => $item['audiences'],
			'review_after_gmt'       => $item['review_after_gmt'],
			'created_gmt'            => $item['created_gmt'],
			'updated_gmt'            => $item['updated_gmt'],
		];
	}

	// =========================================================================
	// Error handling (T-6.6).
	// =========================================================================

	/**
	 * Ensure a WP_Error has an HTTP status code in its data.
	 *
	 * Maps internal error codes to appropriate HTTP status codes. Preserves
	 * any existing data on the error while adding/setting the status.
	 *
	 * @param \WP_Error $error The error to augment.
	 * @return \WP_Error The error with status data set.
	 */
	private function add_error_status( \WP_Error $error ): \WP_Error {
		$code            = $error->get_error_code();
		$normalized_code = $this->normalize_error_code( $code );
		$data            = $error->get_error_data( $code );
		$status          = $this->error_code_to_status( $normalized_code );

		if ( ! is_array( $data ) ) {
			$data = [];
		}

		$data['status'] = $status;

		if ( $normalized_code !== $code ) {
			$data['original_code'] = $code;

			return new \WP_Error(
				$normalized_code,
				$error->get_error_message( $code ),
				$data
			);
		}

		$error->add_data( $data, $code );

		return $error;
	}

	/**
	 * Normalize internal or core validation codes to the public REST contract.
	 *
	 * @param string $code Raw error code.
	 * @return string
	 */
	private function normalize_error_code( string $code ): string {
		return match ( $code ) {
			'aicx_missing_title',
			'aicx_missing_content',
			'aicx_missing_source_identity',
			'aicx_missing_source',
			'aicx_usage_missing_item_id',
			'aicx_usage_missing_consumer',
			'rest_missing_callback_param' => 'aicx_missing_required',

			'aicx_usage_invalid_feedback',
			'aicx_usage_invalid_edit_bucket',
			'aicx_usage_empty_batch',
			'aicx_usage_invalid_event',
			'rest_invalid_param' => 'aicx_invalid_param',

			'aicx_usage_invalid_item',
			'aicx_update_not_found' => 'aicx_not_found',

			default => $code,
		};
	}

	/**
	 * Map an internal WP_Error code to an HTTP status code.
	 *
	 * @param string $code WP_Error code.
	 * @return int HTTP status code.
	 */
	private function error_code_to_status( string $code ): int {
		return match ( $code ) {
			// 403 Forbidden.
			'aicx_forbidden' => 403,

			// 404 Not Found.
			'aicx_not_found',
			'aicx_usage_invalid_item',
			'aicx_update_not_found' => 404,

			// 400 Bad Request (validation and input errors).
			'aicx_invalid_param',
			'aicx_missing_required',
			'aicx_missing_source_identity',
			'aicx_missing_source',
			'aicx_missing_title',
			'aicx_missing_content',
			'aicx_insert_missing_title',
			'aicx_insert_missing_content',
			'aicx_update_invalid_id',
			'aicx_usage_missing_item_id',
			'aicx_usage_missing_consumer',
			'aicx_usage_invalid_feedback',
			'aicx_usage_invalid_edit_bucket',
			'aicx_usage_empty_batch',
			'aicx_usage_invalid_event' => 400,

			// 500 Internal Server Error (unexpected failures).
			default => 500,
		};
	}
}
