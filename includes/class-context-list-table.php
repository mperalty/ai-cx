<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * WP_List_Table implementation for the Context Library screen.
 *
 * Displays context items with filtering, sorting, pagination,
 * row actions, and bulk actions.
 */
class Context_List_Table extends \WP_List_Table {

	private Repository $repository;

	public function __construct( Repository $repository ) {
		$this->repository = $repository;

		parent::__construct( [
			'singular' => 'context-item',
			'plural'   => 'context-items',
			'ajax'     => false,
		] );
	}

	// =========================================================================
	// Columns.
	// =========================================================================

	public function get_columns(): array {
		return [
			'cb'              => '<input type="checkbox" />',
			'title'           => __( 'Title', 'ai-context-registry' ),
			'source_type'     => __( 'Source', 'ai-context-registry' ),
			'task_types'      => __( 'Task Types', 'ai-context-registry' ),
			'domains'         => __( 'Domains', 'ai-context-registry' ),
			'usefulness_score' => __( 'Usefulness', 'ai-context-registry' ),
			'sensitivity'     => __( 'Sensitivity', 'ai-context-registry' ),
			'freshness_class' => __( 'Freshness', 'ai-context-registry' ),
			'last_used_gmt'   => __( 'Last Used', 'ai-context-registry' ),
			'status'          => __( 'Status', 'ai-context-registry' ),
		];
	}

	public function get_sortable_columns(): array {
		return [
			'title'            => [ 'title', false ],
			'usefulness_score' => [ 'usefulness_score', true ],
			'last_used_gmt'    => [ 'last_used_gmt', true ],
			'status'           => [ 'status', false ],
		];
	}

	protected function get_default_primary_column_name(): string {
		return 'title';
	}

	// =========================================================================
	// Column rendering.
	// =========================================================================

	public function column_cb( $item ): string {
		return sprintf(
			'<input type="checkbox" name="item_ids[]" value="%d" />',
			$item['id']
		);
	}

	public function column_title( $item ): string {
		$edit_url = admin_url( 'admin.php?page=aicx-edit&item_id=' . $item['id'] );
		$title    = sprintf(
			'<strong><a href="%s" class="row-title">%s</a></strong>',
			esc_url( $edit_url ),
			esc_html( $item['title'] )
		);

		return $title . $this->row_actions( $this->get_row_action_links( $item ) );
	}

	public function column_source_type( $item ): string {
		$source = $item['source_type'];
		if ( '' === $source || null === $source ) {
			return '<span class="aicx-muted">' . esc_html__( 'Manual', 'ai-context-registry' ) . '</span>';
		}
		return esc_html( $source );
	}

	public function column_task_types( $item ): string {
		return $this->render_facet_badges( $item['task_types'] ?? [] );
	}

	public function column_domains( $item ): string {
		return $this->render_facet_badges( $item['domains'] ?? [] );
	}

	public function column_usefulness_score( $item ): string {
		$score = (float) $item['usefulness_score'];
		$class = 'aicx-score';

		// Use light bands that match the registry's 0.05-0.95 usefulness scale.
		if ( $score >= 0.70 ) {
			$class .= ' aicx-score--high';
		} elseif ( $score >= 0.40 ) {
			$class .= ' aicx-score--medium';
		} elseif ( $score > 0.0 ) {
			$class .= ' aicx-score--low';
		}

		return sprintf(
			'<span class="%s">%s</span>',
			esc_attr( $class ),
			esc_html( number_format( $score, 1 ) )
		);
	}

	public function column_sensitivity( $item ): string {
		return esc_html( ucfirst( $item['sensitivity'] ) );
	}

	public function column_freshness_class( $item ): string {
		$labels = [
			'evergreen'      => __( 'Evergreen', 'ai-context-registry' ),
			'time_sensitive'  => __( 'Time-sensitive', 'ai-context-registry' ),
		];
		return esc_html( $labels[ $item['freshness_class'] ] ?? $item['freshness_class'] );
	}

	public function column_last_used_gmt( $item ): string {
		if ( empty( $item['last_used_gmt'] ) || '0000-00-00 00:00:00' === $item['last_used_gmt'] ) {
			return '<span class="aicx-muted">' . esc_html__( 'Never', 'ai-context-registry' ) . '</span>';
		}

		$timestamp = strtotime( $item['last_used_gmt'] );
		return sprintf(
			'<abbr title="%s">%s</abbr>',
			esc_attr( gmdate( 'Y-m-d H:i:s', $timestamp ) ),
			esc_html( human_time_diff( $timestamp, time() ) . ' ' . __( 'ago', 'ai-context-registry' ) )
		);
	}

	public function column_status( $item ): string {
		$labels = [
			'active'       => __( 'Active', 'ai-context-registry' ),
			'needs_review' => __( 'Needs Review', 'ai-context-registry' ),
			'archived'     => __( 'Archived', 'ai-context-registry' ),
		];

		$status = $item['status'];
		$label  = $labels[ $status ] ?? $status;

		return sprintf(
			'<span class="aicx-status aicx-status--%s">%s</span>',
			esc_attr( $status ),
			esc_html( $label )
		);
	}

	public function column_default( $item, $column_name ): string {
		return esc_html( $item[ $column_name ] ?? '' );
	}

	// =========================================================================
	// Row actions.
	// =========================================================================

	private function get_row_action_links( array $item ): array {
		$actions = [];

		$edit_url = admin_url( 'admin.php?page=aicx-edit&item_id=' . $item['id'] );
		$actions['edit'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $edit_url ),
			esc_html__( 'Edit', 'ai-context-registry' )
		);

		if ( 'archived' !== $item['status'] ) {
			$archive_url = wp_nonce_url(
				admin_url( 'admin.php?page=aicx-context-library&action=archive&item_id=' . $item['id'] ),
				'aicx_row_action_' . $item['id']
			);
			$actions['archive'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $archive_url ),
				esc_html__( 'Archive', 'ai-context-registry' )
			);
		}

		if ( 'needs_review' !== $item['status'] ) {
			$review_url = wp_nonce_url(
				admin_url( 'admin.php?page=aicx-context-library&action=needs_review&item_id=' . $item['id'] ),
				'aicx_row_action_' . $item['id']
			);
			$actions['needs_review'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $review_url ),
				esc_html__( 'Mark as Needs Review', 'ai-context-registry' )
			);
		}

		$delete_url = wp_nonce_url(
			admin_url( 'admin.php?page=aicx-context-library&action=delete&item_id=' . $item['id'] ),
			'aicx_row_action_' . $item['id']
		);
		$actions['delete'] = sprintf(
			'<a href="%s" class="submitdelete" onclick="return confirm(\'%s\');">%s</a>',
			esc_url( $delete_url ),
			esc_js( __( 'Are you sure you want to permanently delete this item? This cannot be undone.', 'ai-context-registry' ) ),
			esc_html__( 'Delete Permanently', 'ai-context-registry' )
		);

		return $actions;
	}

	// =========================================================================
	// Bulk actions.
	// =========================================================================

	protected function get_bulk_actions(): array {
		return [
			'bulk_archive'      => __( 'Archive', 'ai-context-registry' ),
			'bulk_needs_review' => __( 'Mark as Needs Review', 'ai-context-registry' ),
			'bulk_delete'       => __( 'Delete Permanently', 'ai-context-registry' ),
		];
	}

	// =========================================================================
	// Status tabs (views).
	// =========================================================================

	protected function get_views(): array {
		$current = $this->get_current_status_filter();
		$base    = admin_url( 'admin.php?page=aicx-context-library' );

		$counts = [
			'all'          => $this->repository->count( [] ),
			'active'       => $this->repository->count( [ 'status' => 'active' ] ),
			'needs_review' => $this->repository->count( [ 'status' => 'needs_review' ] ),
			'archived'     => $this->repository->count( [ 'status' => 'archived' ] ),
		];

		$views = [];

		$views['all'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%s)</span></a>',
			esc_url( $base ),
			'all' === $current ? 'current' : '',
			esc_html__( 'All', 'ai-context-registry' ),
			number_format_i18n( $counts['all'] )
		);

		$views['active'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%s)</span></a>',
			esc_url( add_query_arg( 'status', 'active', $base ) ),
			'active' === $current ? 'current' : '',
			esc_html__( 'Active', 'ai-context-registry' ),
			number_format_i18n( $counts['active'] )
		);

		$views['needs_review'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%s)</span></a>',
			esc_url( add_query_arg( 'status', 'needs_review', $base ) ),
			'needs_review' === $current ? 'current' : '',
			esc_html__( 'Needs Review', 'ai-context-registry' ),
			number_format_i18n( $counts['needs_review'] )
		);

		$views['archived'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%s)</span></a>',
			esc_url( add_query_arg( 'status', 'archived', $base ) ),
			'archived' === $current ? 'current' : '',
			esc_html__( 'Archived', 'ai-context-registry' ),
			number_format_i18n( $counts['archived'] )
		);

		return $views;
	}

	// =========================================================================
	// Extra tablenav (dropdown filters).
	// =========================================================================

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		echo '<div class="alignleft actions">';

		// Source type dropdown.
		$this->render_dropdown(
			'source_type',
			__( 'All Sources', 'ai-context-registry' ),
			$this->get_distinct_source_types()
		);

		// Sensitivity dropdown.
		$this->render_dropdown(
			'sensitivity',
			__( 'All Sensitivities', 'ai-context-registry' ),
			[
				'public'     => __( 'Public', 'ai-context-registry' ),
				'internal'   => __( 'Internal', 'ai-context-registry' ),
				'restricted' => __( 'Restricted', 'ai-context-registry' ),
			]
		);

		// Freshness class dropdown.
		$this->render_dropdown(
			'freshness_class',
			__( 'All Freshness', 'ai-context-registry' ),
			[
				'evergreen'     => __( 'Evergreen', 'ai-context-registry' ),
				'time_sensitive' => __( 'Time-sensitive', 'ai-context-registry' ),
			]
		);

		// Task type dropdown (facet-driven).
		$this->render_dropdown(
			'task_type',
			__( 'All Task Types', 'ai-context-registry' ),
			$this->get_distinct_facet_values( 'task_type' )
		);

		// Domain dropdown (facet-driven).
		$this->render_dropdown(
			'domain',
			__( 'All Domains', 'ai-context-registry' ),
			$this->get_distinct_facet_values( 'domain' )
		);

		submit_button( __( 'Filter', 'ai-context-registry' ), '', 'filter_action', false );

		echo '</div>';
	}

	// =========================================================================
	// Prepare items.
	// =========================================================================

	public function prepare_items(): void {
		$per_page = $this->get_items_per_page( 'aicx_items_per_page', 20 );

		$query_args = $this->build_query_args( $per_page );

		$this->items = $this->repository->query( $query_args );
		$total_items = $this->repository->count( $query_args );

		$this->set_pagination_args( [
			'total_items' => $total_items,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total_items / $per_page ),
		] );

		$this->_column_headers = [
			$this->get_columns(),
			[], // hidden columns
			$this->get_sortable_columns(),
			$this->get_default_primary_column_name(),
		];
	}

	// =========================================================================
	// Empty state.
	// =========================================================================

	public function no_items(): void {
		if ( $this->has_active_filters() ) {
			echo '<p>' . esc_html__( 'No context items match your filters.', 'ai-context-registry' ) . '</p>';
			printf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'admin.php?page=aicx-context-library' ) ),
				esc_html__( 'Reset all filters', 'ai-context-registry' )
			);
		} else {
			echo '<p>' . esc_html__( 'No context items have been registered yet.', 'ai-context-registry' ) . '</p>';
			printf(
				'<p><a href="%s" class="button button-primary">%s</a></p>',
				esc_url( admin_url( 'admin.php?page=aicx-add-new' ) ),
				esc_html__( 'Add New Context Item', 'ai-context-registry' )
			);
		}
	}

	// =========================================================================
	// Private helpers.
	// =========================================================================

	private function build_query_args( int $per_page ): array {
		$args = [
			'per_page' => $per_page,
			'page'     => $this->get_pagenum(),
			'orderby'  => 'updated_gmt',
			'order'    => 'DESC',
		];

		// Status filter.
		$status = $this->get_current_status_filter();
		if ( 'all' !== $status ) {
			$args['status'] = $status;
		}

		// Sorting from column headers.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['orderby'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['orderby'] = sanitize_text_field( wp_unslash( $_GET['orderby'] ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['order'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['order'] = sanitize_text_field( wp_unslash( $_GET['order'] ) );
		}

		// Dropdown filters.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['source_type'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['source_type'] = sanitize_text_field( wp_unslash( $_GET['source_type'] ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['sensitivity'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['sensitivity'] = sanitize_text_field( wp_unslash( $_GET['sensitivity'] ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['freshness_class'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['freshness_class'] = sanitize_text_field( wp_unslash( $_GET['freshness_class'] ) );
		}

		// Facet-driven filters.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['task_type'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['task_type'] = sanitize_text_field( wp_unslash( $_GET['task_type'] ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['domain'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['domains'] = sanitize_text_field( wp_unslash( $_GET['domain'] ) );
		}

		// Text search.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['s'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['search'] = sanitize_text_field( wp_unslash( $_GET['s'] ) );
		}

		return $args;
	}

	private function get_current_status_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : 'all';

		if ( in_array( $status, [ 'active', 'needs_review', 'archived' ], true ) ) {
			return $status;
		}

		return 'all';
	}

	private function has_active_filters(): bool {
		$filter_keys = [ 'status', 'source_type', 'sensitivity', 'freshness_class', 'task_type', 'domain', 's' ];

		foreach ( $filter_keys as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! empty( $_GET[ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	private function render_facet_badges( array $values ): string {
		if ( empty( $values ) ) {
			return '<span class="aicx-muted">&mdash;</span>';
		}

		$badges = array_map(
			static fn( string $v ): string => sprintf(
				'<span class="aicx-badge">%s</span>',
				esc_html( $v )
			),
			$values
		);

		return implode( ' ', $badges );
	}

	private function render_dropdown( string $name, string $all_label, array $options ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = isset( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';

		echo '<select name="' . esc_attr( $name ) . '">';
		echo '<option value="">' . esc_html( $all_label ) . '</option>';

		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $current, (string) $value, false ),
				esc_html( $label )
			);
		}

		echo '</select>';
	}

	private function get_distinct_source_types(): array {
		global $wpdb;

		$table = $this->repository->items_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT source_type FROM {$table} WHERE source_type != %s ORDER BY source_type ASC",
				''
			)
		);

		$options = [];
		foreach ( $rows as $source ) {
			$options[ $source ] = ucfirst( $source );
		}

		return $options;
	}

	private function get_distinct_facet_values( string $facet_type ): array {
		global $wpdb;

		$table = $this->repository->facets_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT DISTINCT facet_value FROM {$table} WHERE facet_type = %s ORDER BY facet_value ASC",
				$facet_type
			)
		);

		$options = [];
		foreach ( $rows as $value ) {
			$options[ $value ] = ucfirst( str_replace( [ '-', '_' ], ' ', $value ) );
		}

		return $options;
	}
}
