<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin menu, list table, and screen setup for the AI Context Registry.
 *
 * Registers the top-level menu, submenus, admin assets, and handles
 * row and bulk actions for the Context Library screen.
 */
class Admin {

	private Repository $repository;

	/**
	 * @param Repository $repository Item CRUD layer.
	 */
	public function __construct( Repository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Register WordPress hooks for admin screens.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// Handle row and bulk actions before headers are sent.
		add_action( 'admin_init', [ $this, 'handle_actions' ] );

		// Handle add/edit form submissions before headers are sent.
		add_action( 'admin_init', [ $this, 'handle_form_submission' ] );
	}

	// =========================================================================
	// Menu registration.
	// =========================================================================

	/**
	 * Register admin pages under the Tools menu.
	 */
	public function register_menu(): void {
		add_management_page(
			__( 'AI Context', 'ai-context-registry' ),
			__( 'AI Context', 'ai-context-registry' ),
			'manage_ai_context',
			'aicx-context-library',
			[ $this, 'render_library_page' ]
		);

		// Hidden subpages (no visible menu link).
		add_submenu_page(
			null,
			__( 'Add New Context Item', 'ai-context-registry' ),
			'',
			'edit_ai_context',
			'aicx-add-new',
			[ $this, 'render_add_new_page' ]
		);

		add_submenu_page(
			null,
			__( 'Review Queue', 'ai-context-registry' ),
			'',
			'review_ai_context',
			'aicx-review-queue',
			[ $this, 'render_review_queue_placeholder' ]
		);

		add_submenu_page(
			null,
			__( 'Edit Context Item', 'ai-context-registry' ),
			'',
			'edit_ai_context',
			'aicx-edit',
			[ $this, 'render_edit_page' ]
		);
	}

	// =========================================================================
	// Asset enqueue.
	// =========================================================================

	/**
	 * Enqueue admin CSS and JS only on plugin screens.
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! $this->is_plugin_screen( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style(
			'aicx-admin',
			AICX_PLUGIN_URL . 'assets/admin.css',
			[],
			AICX_VERSION
		);

		wp_enqueue_script(
			'aicx-admin',
			AICX_PLUGIN_URL . 'assets/admin.js',
			[],
			AICX_VERSION,
			true
		);
	}

	// =========================================================================
	// Action handling.
	// =========================================================================

	/**
	 * Handle row actions and bulk actions before headers are sent.
	 */
	public function handle_actions(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || 'aicx-context-library' !== $_GET['page'] ) {
			return;
		}

		$this->handle_row_actions();
		$this->handle_bulk_actions();
	}

	/**
	 * Process single-item row actions (archive, needs_review, delete).
	 */
	private function handle_row_actions(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['action'] ) || empty( $_GET['item_id'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action  = sanitize_text_field( wp_unslash( $_GET['action'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$item_id = absint( $_GET['item_id'] );

		if ( ! in_array( $action, [ 'archive', 'needs_review', 'delete' ], true ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_ai_context' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'ai-context-registry' ) );
		}

		check_admin_referer( 'aicx_row_action_' . $item_id );

		$result = $this->execute_action( $action, $item_id );

		$redirect_args = [
			'page' => 'aicx-context-library',
		];

		if ( is_wp_error( $result ) ) {
			$redirect_args['aicx_error'] = $result->get_error_code();
		} else {
			$redirect_args['aicx_action']  = $action;
			$redirect_args['aicx_updated'] = 1;
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Process bulk actions (bulk_archive, bulk_needs_review, bulk_delete).
	 */
	private function handle_bulk_actions(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) && '-1' !== $_GET['action']
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( $_GET['action'] ) )
			: '';

		if ( '' === $action ) {
			// Check action2 (bottom bulk action selector).
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$action = isset( $_GET['action2'] ) && '-1' !== $_GET['action2']
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				? sanitize_text_field( wp_unslash( $_GET['action2'] ) )
				: '';
		}

		if ( ! in_array( $action, [ 'bulk_archive', 'bulk_needs_review', 'bulk_delete' ], true ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_ai_context' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'ai-context-registry' ) );
		}

		check_admin_referer( 'bulk-context-items' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$item_ids = isset( $_GET['item_ids'] ) ? array_map( 'absint', (array) $_GET['item_ids'] ) : [];
		$item_ids = array_filter( $item_ids );

		if ( empty( $item_ids ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aicx-context-library' ) );
			exit;
		}

		$single_action = str_replace( 'bulk_', '', $action );
		$updated       = 0;

		foreach ( $item_ids as $id ) {
			$result = $this->execute_action( $single_action, $id );
			if ( true === $result ) {
				++$updated;
			}
		}

		wp_safe_redirect( add_query_arg(
			[
				'page'         => 'aicx-context-library',
				'aicx_action'  => $single_action,
				'aicx_updated' => $updated,
			],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	/**
	 * Execute a single action on an item.
	 *
	 * @param string $action  One of: archive, needs_review, delete.
	 * @param int    $item_id The item ID.
	 * @return bool|\WP_Error
	 */
	private function execute_action( string $action, int $item_id ): bool|\WP_Error {
		return match ( $action ) {
			'archive'      => $this->repository->change_status( $item_id, 'archived' ),
			'needs_review' => $this->repository->change_status( $item_id, 'needs_review' ),
			'delete'       => $this->repository->delete( $item_id ),
			default        => new \WP_Error( 'aicx_invalid_action', __( 'Invalid action.', 'ai-context-registry' ) ),
		};
	}

	// =========================================================================
	// Page renderers.
	// =========================================================================

	/**
	 * Render the Context Library list table page.
	 */
	public function render_library_page(): void {
		require_once AICX_PLUGIN_DIR . 'includes/class-context-list-table.php';

		$list_table = new Context_List_Table( $this->repository );
		$list_table->prepare_items();

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Context Library', 'ai-context-registry' ) . '</h1>';
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( admin_url( 'admin.php?page=aicx-add-new' ) ),
			esc_html__( 'Add New', 'ai-context-registry' )
		);
		echo '<hr class="wp-header-end">';

		$this->render_admin_notices();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="aicx-context-library" />';

		// Preserve the status tab when filtering.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['status'] ) ) {
			printf(
				'<input type="hidden" name="status" value="%s" />',
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				esc_attr( sanitize_text_field( wp_unslash( $_GET['status'] ) ) )
			);
		}

		$list_table->views();
		$list_table->search_box( __( 'Search Context', 'ai-context-registry' ), 'aicx-search' );
		$list_table->display();
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Render the Add New context item form.
	 */
	public function render_add_new_page(): void {
		$this->render_item_form( null );
	}

	/**
	 * Render placeholder for the Review Queue page (Phase 9 implementation).
	 */
	public function render_review_queue_placeholder(): void {
		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Review Queue', 'ai-context-registry' ) . '</h1>';
		echo '<p>' . esc_html__( 'The review queue interface will be available in a future update.', 'ai-context-registry' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Render the Edit context item form.
	 */
	public function render_edit_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$item_id = isset( $_GET['item_id'] ) ? absint( $_GET['item_id'] ) : 0;

		if ( 0 === $item_id ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>';
			esc_html_e( 'No item specified.', 'ai-context-registry' );
			echo '</p></div></div>';
			return;
		}

		$item = $this->repository->get( $item_id );

		if ( null === $item ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>';
			esc_html_e( 'Context item not found.', 'ai-context-registry' );
			echo '</p></div></div>';
			return;
		}

		$this->render_item_form( $item );
	}

	// =========================================================================
	// Add/Edit form submission.
	// =========================================================================

	/**
	 * Handle add/edit form POST submission before headers are sent.
	 */
	public function handle_form_submission(): void {
		if ( ! isset( $_POST['aicx_form_action'] ) ) {
			return;
		}

		$form_action = sanitize_text_field( wp_unslash( $_POST['aicx_form_action'] ) );

		if ( 'save' === $form_action ) {
			$this->process_save();
		}
	}

	/**
	 * Process a save (create or update) from the add/edit form.
	 */
	private function process_save(): void {
		check_admin_referer( 'aicx_save_item', 'aicx_save_nonce' );

		if ( ! current_user_can( 'edit_ai_context' ) ) {
			wp_die( esc_html__( 'You do not have permission to edit context items.', 'ai-context-registry' ) );
		}

		$item_id = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0;
		$is_edit = $item_id > 0;

		// Collect and sanitize form data.
		$data = $this->collect_form_data();

		if ( is_wp_error( $data ) ) {
			$this->redirect_with_error( $item_id, $data->get_error_code() );
			return;
		}

		// Validate required fields.
		if ( empty( $data['title'] ) ) {
			$this->redirect_with_error( $item_id, 'missing_title' );
			return;
		}

		if ( empty( $data['content_raw'] ) ) {
			$this->redirect_with_error( $item_id, 'missing_content' );
			return;
		}

		if ( $is_edit ) {
			$result = $this->repository->update( $item_id, $data );

			if ( is_wp_error( $result ) ) {
				$this->redirect_with_error( $item_id, $result->get_error_code() );
				return;
			}

			wp_safe_redirect( add_query_arg(
				[
					'page'         => 'aicx-edit',
					'item_id'      => $item_id,
					'aicx_updated' => 1,
				],
				admin_url( 'admin.php' )
			) );
			exit;
		}

		// Insert new item.
		$result = $this->repository->insert( $data );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_error( 0, $result->get_error_code() );
			return;
		}

		wp_safe_redirect( add_query_arg(
			[
				'page'         => 'aicx-edit',
				'item_id'      => $result,
				'aicx_created' => 1,
			],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	/**
	 * Collect and sanitize form data from POST.
	 *
	 * @return array|\WP_Error Sanitized item data array.
	 */
	private function collect_form_data(): array|\WP_Error {
		$data = [];

		// Text fields.
		$data['title'] = isset( $_POST['title'] )
			? sanitize_text_field( wp_unslash( $_POST['title'] ) )
			: '';

		// Content fields — allow safe text structure, strip unsafe markup.
		$data['content_raw'] = isset( $_POST['content_raw'] )
			? sanitize_textarea_field( wp_unslash( $_POST['content_raw'] ) )
			: '';
		$data['content_summary'] = isset( $_POST['content_summary'] )
			? sanitize_textarea_field( wp_unslash( $_POST['content_summary'] ) )
			: '';
		$data['content_compact'] = isset( $_POST['content_compact'] )
			? sanitize_textarea_field( wp_unslash( $_POST['content_compact'] ) )
			: '';

		// Source fields.
		$data['source_type'] = isset( $_POST['source_type'] )
			? sanitize_text_field( wp_unslash( $_POST['source_type'] ) )
			: '';
		$data['source_ref'] = isset( $_POST['source_ref'] )
			? sanitize_text_field( wp_unslash( $_POST['source_ref'] ) )
			: '';

		// Facets — comma-separated input to arrays.
		$data['task_types'] = $this->parse_tag_input( $_POST['task_types'] ?? '' );
		$data['domains']    = $this->parse_tag_input( $_POST['domains'] ?? '' );
		$data['audiences']  = $this->parse_tag_input( $_POST['audiences'] ?? '' );

		// Enum fields with validation.
		$freshness_class = isset( $_POST['freshness_class'] )
			? sanitize_text_field( wp_unslash( $_POST['freshness_class'] ) )
			: '';
		$data['freshness_class'] = in_array( $freshness_class, Repository::VALID_FRESHNESS, true )
			? $freshness_class
			: 'evergreen';

		$sensitivity = isset( $_POST['sensitivity'] )
			? sanitize_text_field( wp_unslash( $_POST['sensitivity'] ) )
			: '';
		$data['sensitivity'] = in_array( $sensitivity, Repository::VALID_SENSITIVITY, true )
			? $sensitivity
			: 'public';

		$status = isset( $_POST['status'] )
			? sanitize_text_field( wp_unslash( $_POST['status'] ) )
			: '';
		$data['status'] = in_array( $status, Repository::VALID_STATUSES, true )
			? $status
			: 'active';

		// Numeric — clamped by Repository, but pre-cast here.
		$manual_priority = isset( $_POST['manual_priority'] )
			? absint( $_POST['manual_priority'] )
			: 5;
		$data['manual_priority'] = max( 1, min( 10, $manual_priority ) );

		// Review date.
		$review_after_gmt = isset( $_POST['review_after_gmt'] )
			? sanitize_text_field( wp_unslash( $_POST['review_after_gmt'] ) )
			: '';
		$data['review_after_gmt'] = $this->normalize_review_after_gmt_input( $review_after_gmt );

		if ( is_wp_error( $data['review_after_gmt'] ) ) {
			return $data['review_after_gmt'];
		}

		return $data;
	}

	/**
	 * Parse comma-separated or newline-separated tag input into an array.
	 *
	 * @param string|array $input Raw input value.
	 * @return string[] Array of trimmed, non-empty tag values.
	 */
	private function parse_tag_input( $input ): array {
		if ( is_array( $input ) ) {
			return $input;
		}

		$input = sanitize_textarea_field( wp_unslash( (string) $input ) );

		$values = preg_split( '/[,\n]+/', $input );
		$values = array_map( 'trim', $values );
		$values = array_filter( $values, fn( $v ) => '' !== $v );

		return array_values( $values );
	}

	/**
	 * Normalize a review_after datetime from the form input.
	 *
	 * The datetime-local input submits site-local time. This method
	 * converts it to GMT for storage, or returns null for empty input.
	 *
	 * @param string $input Raw datetime string from the form (site-local, 'Y-m-d\TH:i' format).
	 * @return string|null|\WP_Error GMT datetime string, null if empty, or WP_Error on invalid format.
	 */
	private function normalize_review_after_gmt_input( string $input ): string|null|\WP_Error {
		$input = trim( $input );

		if ( '' === $input ) {
			return null;
		}

		// datetime-local submits as 'YYYY-MM-DDTHH:MM' or 'YYYY-MM-DDTHH:MM:SS'.
		$input = str_replace( 'T', ' ', $input );

		// Validate format.
		$timestamp = strtotime( $input );
		if ( false === $timestamp ) {
			return new \WP_Error(
				'aicx_invalid_review_date',
				__( 'Invalid review date format.', 'ai-context-registry' )
			);
		}

		// Convert site-local time to GMT.
		return get_gmt_from_date( $input, 'Y-m-d H:i:s' );
	}

	/**
	 * Redirect back to the form with an error code.
	 *
	 * @param int    $item_id The item ID (0 for add new).
	 * @param string $error   Error code.
	 */
	private function redirect_with_error( int $item_id, string $error ): void {
		$args = [ 'aicx_error' => $error ];

		if ( $item_id > 0 ) {
			$args['page']    = 'aicx-edit';
			$args['item_id'] = $item_id;
		} else {
			$args['page'] = 'aicx-add-new';
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	// =========================================================================
	// Add/Edit form renderer.
	// =========================================================================

	/**
	 * Render the add/edit form for a context item.
	 *
	 * @param array|null $item Existing item data (null for Add New).
	 */
	private function render_item_form( ?array $item ): void {
		$is_edit = null !== $item;
		$title   = $is_edit
			? __( 'Edit Context Item', 'ai-context-registry' )
			: __( 'Add New Context Item', 'ai-context-registry' );

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( $title ) . '</h1>';

		// Notices.
		$this->render_form_notices();

		// Source-backed overwrite notice (T-8.6).
		if ( $is_edit && ! empty( $item['source_ref'] ) ) {
			echo '<div class="notice notice-info"><p>';
			esc_html_e(
				'This item is linked to an external source. Future adapter syncs may overwrite source-backed content.',
				'ai-context-registry'
			);
			echo '</p></div>';
		}

		echo '<form method="post" id="aicx-item-form">';
		wp_nonce_field( 'aicx_save_item', 'aicx_save_nonce' );
		echo '<input type="hidden" name="aicx_form_action" value="save" />';

		if ( $is_edit ) {
			printf( '<input type="hidden" name="item_id" value="%d" />', absint( $item['id'] ) );
		}

		echo '<div id="poststuff"><div id="post-body" class="metabox-holder columns-2">';

		// Main column.
		echo '<div id="post-body-content">';
		$this->render_content_fields( $item );
		echo '</div>';

		// Sidebar.
		echo '<div id="postbox-container-1" class="postbox-container">';
		$this->render_publish_box( $item );
		$this->render_metadata_fields( $item );
		$this->render_token_estimates( $item );

		if ( $is_edit ) {
			$this->render_readonly_metadata( $item );
			$this->render_actions_box( $item );
		}

		echo '</div>'; // postbox-container-1.

		echo '</div></div>'; // post-body, poststuff.
		echo '</form>';
		echo '</div>'; // wrap.
	}

	/**
	 * Render the main content fields (title, raw, summary, compact).
	 *
	 * @param array|null $item Existing item data or null.
	 */
	private function render_content_fields( ?array $item ): void {
		$title           = $item['title'] ?? '';
		$content_raw     = $item['content_raw'] ?? '';
		$content_summary = $item['content_summary'] ?? '';
		$content_compact = $item['content_compact'] ?? '';

		echo '<div id="titlediv">';
		printf(
			'<input type="text" name="title" id="title" value="%s" placeholder="%s" class="large-text" required />',
			esc_attr( $title ),
			esc_attr__( 'Context item title', 'ai-context-registry' )
		);
		echo '</div>';

		echo '<div class="aicx-content-section">';

		// Raw content.
		echo '<div class="aicx-field-group">';
		echo '<label for="content_raw"><strong>' . esc_html__( 'Raw Content', 'ai-context-registry' ) . '</strong> ';
		echo '<span class="required">*</span></label>';
		echo '<p class="description">'
			. esc_html__( 'Enter prompt-ready plain text. Avoid arbitrary HTML — content is stored as-is for AI consumption.', 'ai-context-registry' )
			. '</p>';
		printf(
			'<textarea name="content_raw" id="content_raw" class="large-text aicx-token-source" rows="12" required>%s</textarea>',
			esc_textarea( $content_raw )
		);
		printf(
			'<p class="aicx-token-count" data-field="raw">%s <span class="aicx-token-value">%d</span></p>',
			esc_html__( 'Estimated tokens:', 'ai-context-registry' ),
			$item ? absint( $item['token_estimate_raw'] ) : 0
		);
		echo '</div>';

		// Summary.
		echo '<div class="aicx-field-group">';
		echo '<label for="content_summary"><strong>' . esc_html__( 'Summary', 'ai-context-registry' ) . '</strong></label>';
		echo '<p class="description">'
			. esc_html__( 'A condensed version of the content for medium-detail retrieval.', 'ai-context-registry' )
			. '</p>';
		printf(
			'<textarea name="content_summary" id="content_summary" class="large-text aicx-token-source" rows="6">%s</textarea>',
			esc_textarea( $content_summary )
		);
		printf(
			'<p class="aicx-token-count" data-field="summary">%s <span class="aicx-token-value">%d</span></p>',
			esc_html__( 'Estimated tokens:', 'ai-context-registry' ),
			$item ? absint( $item['token_estimate_summary'] ) : 0
		);
		echo '</div>';

		// Compact.
		echo '<div class="aicx-field-group">';
		echo '<label for="content_compact"><strong>' . esc_html__( 'Compact', 'ai-context-registry' ) . '</strong></label>';
		echo '<p class="description">'
			. esc_html__( 'A minimal representation for budget-constrained retrieval.', 'ai-context-registry' )
			. '</p>';
		printf(
			'<textarea name="content_compact" id="content_compact" class="large-text aicx-token-source" rows="4">%s</textarea>',
			esc_textarea( $content_compact )
		);
		printf(
			'<p class="aicx-token-count" data-field="compact">%s <span class="aicx-token-value">%d</span></p>',
			esc_html__( 'Estimated tokens:', 'ai-context-registry' ),
			$item ? absint( $item['token_estimate_compact'] ) : 0
		);
		echo '</div>';

		echo '</div>'; // aicx-content-section.
	}

	/**
	 * Render the publish/save meta box.
	 *
	 * @param array|null $item Existing item data or null.
	 */
	private function render_publish_box( ?array $item ): void {
		$is_edit = null !== $item;
		$status  = $item['status'] ?? 'active';

		echo '<div class="postbox">';
		echo '<div class="postbox-header"><h2>' . esc_html__( 'Save', 'ai-context-registry' ) . '</h2></div>';
		echo '<div class="inside">';

		// Status dropdown.
		echo '<div class="aicx-field-group">';
		echo '<label for="status">' . esc_html__( 'Status', 'ai-context-registry' ) . '</label><br />';
		echo '<select name="status" id="status">';
		foreach ( Repository::VALID_STATUSES as $opt ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $opt ),
				selected( $status, $opt, false ),
				esc_html( ucwords( str_replace( '_', ' ', $opt ) ) )
			);
		}
		echo '</select>';
		echo '</div>';

		printf(
			'<p><button type="submit" name="aicx_form_action" value="save" class="button button-primary button-large">%s</button></p>',
			esc_html( $is_edit ? __( 'Update Item', 'ai-context-registry' ) : __( 'Create Item', 'ai-context-registry' ) )
		);

		echo '</div></div>';
	}

	/**
	 * Render the metadata sidebar fields.
	 *
	 * @param array|null $item Existing item data or null.
	 */
	private function render_metadata_fields( ?array $item ): void {
		echo '<div class="postbox">';
		echo '<div class="postbox-header"><h2>' . esc_html__( 'Metadata', 'ai-context-registry' ) . '</h2></div>';
		echo '<div class="inside">';

		// Source type.
		echo '<div class="aicx-field-group">';
		echo '<label for="source_type">' . esc_html__( 'Source Type', 'ai-context-registry' ) . '</label><br />';
		printf(
			'<input type="text" name="source_type" id="source_type" value="%s" class="widefat" placeholder="%s" />',
			esc_attr( $item['source_type'] ?? '' ),
			esc_attr__( 'e.g. post, product, manual', 'ai-context-registry' )
		);
		echo '</div>';

		// Source ref.
		echo '<div class="aicx-field-group">';
		echo '<label for="source_ref">' . esc_html__( 'Source Reference', 'ai-context-registry' ) . '</label><br />';
		printf(
			'<input type="text" name="source_ref" id="source_ref" value="%s" class="widefat" placeholder="%s" />',
			esc_attr( $item['source_ref'] ?? '' ),
			esc_attr__( 'e.g. post ID, URL', 'ai-context-registry' )
		);
		echo '</div>';

		// Task types (comma-separated).
		echo '<div class="aicx-field-group">';
		echo '<label for="task_types">' . esc_html__( 'Task Types', 'ai-context-registry' ) . '</label><br />';
		printf(
			'<input type="text" name="task_types" id="task_types" value="%s" class="widefat" placeholder="%s" />',
			esc_attr( implode( ', ', $item['task_types'] ?? [] ) ),
			esc_attr__( 'Comma-separated, e.g. support, onboarding', 'ai-context-registry' )
		);
		echo '</div>';

		// Domains.
		echo '<div class="aicx-field-group">';
		echo '<label for="domains">' . esc_html__( 'Domains', 'ai-context-registry' ) . '</label><br />';
		printf(
			'<input type="text" name="domains" id="domains" value="%s" class="widefat" placeholder="%s" />',
			esc_attr( implode( ', ', $item['domains'] ?? [] ) ),
			esc_attr__( 'Comma-separated, e.g. billing, shipping', 'ai-context-registry' )
		);
		echo '</div>';

		// Audiences.
		echo '<div class="aicx-field-group">';
		echo '<label for="audiences">' . esc_html__( 'Audiences', 'ai-context-registry' ) . '</label><br />';
		printf(
			'<input type="text" name="audiences" id="audiences" value="%s" class="widefat" placeholder="%s" />',
			esc_attr( implode( ', ', $item['audiences'] ?? [] ) ),
			esc_attr__( 'Comma-separated, e.g. customer, agent', 'ai-context-registry' )
		);
		echo '</div>';

		// Freshness class.
		echo '<div class="aicx-field-group">';
		echo '<label for="freshness_class">' . esc_html__( 'Freshness', 'ai-context-registry' ) . '</label><br />';
		$freshness = $item['freshness_class'] ?? 'evergreen';
		echo '<select name="freshness_class" id="freshness_class">';
		foreach ( Repository::VALID_FRESHNESS as $opt ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $opt ),
				selected( $freshness, $opt, false ),
				esc_html( ucwords( str_replace( '_', ' ', $opt ) ) )
			);
		}
		echo '</select>';
		echo '</div>';

		// Sensitivity.
		echo '<div class="aicx-field-group">';
		echo '<label for="sensitivity">' . esc_html__( 'Sensitivity', 'ai-context-registry' ) . '</label><br />';
		$sensitivity = $item['sensitivity'] ?? 'public';
		echo '<select name="sensitivity" id="sensitivity">';
		foreach ( Repository::VALID_SENSITIVITY as $opt ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $opt ),
				selected( $sensitivity, $opt, false ),
				esc_html( ucfirst( $opt ) )
			);
		}
		echo '</select>';
		echo '</div>';

		// Manual priority.
		echo '<div class="aicx-field-group">';
		echo '<label for="manual_priority">' . esc_html__( 'Priority', 'ai-context-registry' ) . '</label><br />';
		printf(
			'<input type="number" name="manual_priority" id="manual_priority" value="%d" min="1" max="10" class="small-text" />',
			absint( $item['manual_priority'] ?? 5 )
		);
		echo ' <span class="description">' . esc_html__( '1 (low) – 10 (high)', 'ai-context-registry' ) . '</span>';
		echo '</div>';

		// Review after date — stored as GMT, displayed in site timezone.
		$review_local = '';
		if ( ! empty( $item['review_after_gmt'] ) ) {
			$review_local = get_date_from_gmt( $item['review_after_gmt'], 'Y-m-d\TH:i' );
		}
		echo '<div class="aicx-field-group">';
		echo '<label for="review_after_gmt">' . esc_html__( 'Review After', 'ai-context-registry' ) . '</label><br />';
		printf(
			'<input type="datetime-local" name="review_after_gmt" id="review_after_gmt" value="%s" class="widefat" />',
			esc_attr( $review_local )
		);
		echo '</div>';

		echo '</div></div>'; // inside, postbox.
	}

	/**
	 * Render the token estimates sidebar box.
	 *
	 * @param array|null $item Existing item data or null.
	 */
	private function render_token_estimates( ?array $item ): void {
		echo '<div class="postbox">';
		echo '<div class="postbox-header"><h2>' . esc_html__( 'Token Estimates', 'ai-context-registry' ) . '</h2></div>';
		echo '<div class="inside">';
		echo '<table class="aicx-token-table">';

		$fields = [
			'raw'     => __( 'Raw', 'ai-context-registry' ),
			'summary' => __( 'Summary', 'ai-context-registry' ),
			'compact' => __( 'Compact', 'ai-context-registry' ),
		];

		foreach ( $fields as $key => $label ) {
			$estimate = $item ? absint( $item[ 'token_estimate_' . $key ] ) : 0;
			printf(
				'<tr><td>%s</td><td class="aicx-token-sidebar-value" data-field="%s">%s</td></tr>',
				esc_html( $label ),
				esc_attr( $key ),
				esc_html( number_format_i18n( $estimate ) )
			);
		}

		echo '</table>';
		echo '<p class="description">' . esc_html__( 'Estimates update as you type.', 'ai-context-registry' ) . '</p>';
		echo '</div></div>';
	}

	/**
	 * Render read-only metadata for edit mode (T-8.5).
	 *
	 * @param array $item Existing item data.
	 */
	private function render_readonly_metadata( array $item ): void {
		echo '<div class="postbox">';
		echo '<div class="postbox-header"><h2>' . esc_html__( 'Item Details', 'ai-context-registry' ) . '</h2></div>';
		echo '<div class="inside">';
		echo '<table class="aicx-details-table">';

		$fields = [
			'id'                => __( 'Item ID', 'ai-context-registry' ),
			'source_uid'        => __( 'Source UID', 'ai-context-registry' ),
			'canonical_hash'    => __( 'Content Hash', 'ai-context-registry' ),
			'created_gmt'       => __( 'Created (GMT)', 'ai-context-registry' ),
			'updated_gmt'       => __( 'Updated (GMT)', 'ai-context-registry' ),
			'usage_count'       => __( 'Usage Count', 'ai-context-registry' ),
			'usefulness_score'  => __( 'Usefulness Score', 'ai-context-registry' ),
			'last_used_gmt'     => __( 'Last Used (GMT)', 'ai-context-registry' ),
			'last_reviewed_gmt' => __( 'Last Reviewed (GMT)', 'ai-context-registry' ),
		];

		foreach ( $fields as $key => $label ) {
			$value = $item[ $key ] ?? '';

			if ( 'usefulness_score' === $key ) {
				$value = number_format( (float) $value, 2 );
			} elseif ( is_numeric( $value ) && in_array( $key, [ 'id', 'usage_count' ], true ) ) {
				$value = number_format_i18n( (int) $value );
			}

			if ( '' === $value || null === $value ) {
				$value = '—';
			}

			// Truncate long hashes for display.
			$display_value = $value;
			if ( in_array( $key, [ 'source_uid', 'canonical_hash' ], true ) && strlen( (string) $value ) > 16 ) {
				$display_value = substr( (string) $value, 0, 16 ) . '…';
			}

			printf(
				'<tr><td><strong>%s</strong></td><td title="%s"><code>%s</code></td></tr>',
				esc_html( $label ),
				esc_attr( (string) $value ),
				esc_html( (string) $display_value )
			);
		}

		echo '</table>';
		echo '</div></div>';
	}

	/**
	 * Render archive and delete action box for edit mode (T-8.8).
	 *
	 * Uses nonce-protected GET links instead of nested forms to avoid
	 * invalid HTML. Actions route through the existing row action handler.
	 *
	 * @param array $item Existing item data.
	 */
	private function render_actions_box( array $item ): void {
		$item_id  = absint( $item['id'] );
		$base_url = admin_url( 'admin.php' );

		echo '<div class="postbox">';
		echo '<div class="postbox-header"><h2>' . esc_html__( 'Actions', 'ai-context-registry' ) . '</h2></div>';
		echo '<div class="inside">';

		// Archive action.
		if ( 'archived' !== ( $item['status'] ?? '' ) ) {
			$archive_url = wp_nonce_url(
				add_query_arg(
					[
						'page'    => 'aicx-context-library',
						'action'  => 'archive',
						'item_id' => $item_id,
					],
					$base_url
				),
				'aicx_row_action_' . $item_id
			);
			printf(
				'<a href="%s" class="button">%s</a> ',
				esc_url( $archive_url ),
				esc_html__( 'Archive Item', 'ai-context-registry' )
			);
		}

		// Delete action.
		$delete_url = wp_nonce_url(
			add_query_arg(
				[
					'page'    => 'aicx-context-library',
					'action'  => 'delete',
					'item_id' => $item_id,
				],
				$base_url
			),
			'aicx_row_action_' . $item_id
		);
		printf(
			'<a href="%s" class="button aicx-delete-button" onclick="return confirm(\'%s\');">%s</a>',
			esc_url( $delete_url ),
			esc_js( __( 'Are you sure you want to permanently delete this item?', 'ai-context-registry' ) ),
			esc_html__( 'Delete Permanently', 'ai-context-registry' )
		);

		echo '</div></div>';
	}

	/**
	 * Render notices for the add/edit form.
	 */
	private function render_form_notices(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['aicx_created'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Context item created successfully.', 'ai-context-registry' );
			echo '</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['aicx_updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Context item updated successfully.', 'ai-context-registry' );
			echo '</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['aicx_error'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$error = sanitize_text_field( wp_unslash( $_GET['aicx_error'] ) );

			$message = match ( $error ) {
				'missing_title'   => __( 'Title is required.', 'ai-context-registry' ),
				'missing_content' => __( 'Raw content is required.', 'ai-context-registry' ),
				default           => sprintf(
					/* translators: %s: error code */
					__( 'An error occurred: %s', 'ai-context-registry' ),
					$error
				),
			};

			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html( $message )
			);
		}
	}

	// =========================================================================
	// Admin notices.
	// =========================================================================

	/**
	 * Render success/error notices after action processing.
	 */
	private function render_admin_notices(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['aicx_error'] ) ) {
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html__( 'An error occurred while processing the action.', 'ai-context-registry' )
			);
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['aicx_updated'] ) || empty( $_GET['aicx_action'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$count  = absint( $_GET['aicx_updated'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = sanitize_text_field( wp_unslash( $_GET['aicx_action'] ) );

		$message = match ( $action ) {
			'archive'      => sprintf(
				/* translators: %d: number of items */
				_n( '%d item archived.', '%d items archived.', $count, 'ai-context-registry' ),
				$count
			),
			'needs_review' => sprintf(
				/* translators: %d: number of items */
				_n( '%d item marked for review.', '%d items marked for review.', $count, 'ai-context-registry' ),
				$count
			),
			'delete'       => sprintf(
				/* translators: %d: number of items */
				_n( '%d item permanently deleted.', '%d items permanently deleted.', $count, 'ai-context-registry' ),
				$count
			),
			default        => '',
		};

		if ( '' !== $message ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( $message )
			);
		}
	}

	// =========================================================================
	// Helpers.
	// =========================================================================

	/**
	 * Check if the current admin screen belongs to this plugin.
	 *
	 * @param string $hook_suffix The admin page hook suffix.
	 */
	private function is_plugin_screen( string $hook_suffix ): bool {
		$plugin_hooks = [
			'tools_page_aicx-context-library',
			'admin_page_aicx-add-new',
			'admin_page_aicx-review-queue',
			'admin_page_aicx-edit',
		];

		return in_array( $hook_suffix, $plugin_hooks, true );
	}
}
