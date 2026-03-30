<?php
/**
 * Unit tests for the public PHP API functions.
 *
 * Tests wrapper delegation to service classes and action hook firing.
 *
 * @package AI_Context_Registry
 */

class Test_Functions extends WP_UnitTestCase {

	/**
	 * Verify aicx_register_context exists and is callable.
	 */
	public function test_register_context_is_callable(): void {
		$this->assertTrue( function_exists( 'aicx_register_context' ) );
	}

	/**
	 * Verify aicx_upsert_context exists and is callable.
	 */
	public function test_upsert_context_is_callable(): void {
		$this->assertTrue( function_exists( 'aicx_upsert_context' ) );
	}

	/**
	 * Verify aicx_update_context exists and is callable.
	 */
	public function test_update_context_is_callable(): void {
		$this->assertTrue( function_exists( 'aicx_update_context' ) );
	}

	/**
	 * Verify aicx_find_context exists and is callable.
	 */
	public function test_find_context_is_callable(): void {
		$this->assertTrue( function_exists( 'aicx_find_context' ) );
	}

	/**
	 * Verify aicx_record_usage exists and is callable.
	 */
	public function test_record_usage_is_callable(): void {
		$this->assertTrue( function_exists( 'aicx_record_usage' ) );
	}

	/**
	 * Verify aicx_get_review_queue exists and is callable.
	 */
	public function test_get_review_queue_is_callable(): void {
		$this->assertTrue( function_exists( 'aicx_get_review_queue' ) );
	}

	/**
	 * aicx_register_context delegates to Repository::insert and returns an ID.
	 */
	public function test_register_context_delegates_to_repository_insert(): void {
		$result = aicx_register_context( [
			'title'       => 'Test Item',
			'content_raw' => 'Test content for delegation check.',
		] );

		$this->assertIsInt( $result );
		$this->assertGreaterThan( 0, $result );
	}

	/**
	 * aicx_register_context returns WP_Error for invalid input.
	 */
	public function test_register_context_returns_wp_error_on_invalid_input(): void {
		$result = aicx_register_context( [] );

		$this->assertWPError( $result );
	}

	/**
	 * aicx_register_context fires the aicx_context_registered action on success.
	 */
	public function test_register_context_fires_action_on_success(): void {
		$fired    = false;
		$hook_id  = null;
		$callback = static function ( int $item_id, array $args ) use ( &$fired, &$hook_id ): void {
			$fired   = true;
			$hook_id = $item_id;
		};

		add_action( 'aicx_context_registered', $callback, 10, 2 );

		$result = aicx_register_context( [
			'title'       => 'Hook Test',
			'content_raw' => 'Testing hook fires.',
		] );

		remove_action( 'aicx_context_registered', $callback, 10 );

		$this->assertTrue( $fired );
		$this->assertSame( $result, $hook_id );
	}

	/**
	 * aicx_register_context does not fire the action on failure.
	 */
	public function test_register_context_does_not_fire_action_on_failure(): void {
		$fired    = false;
		$callback = static function () use ( &$fired ): void {
			$fired = true;
		};

		add_action( 'aicx_context_registered', $callback );

		aicx_register_context( [] );

		remove_action( 'aicx_context_registered', $callback );

		$this->assertFalse( $fired );
	}

	/**
	 * aicx_upsert_context requires source_type and source_ref.
	 */
	public function test_upsert_context_requires_source_identity(): void {
		$result = aicx_upsert_context( [
			'title'       => 'No Source',
			'content_raw' => 'Missing source fields.',
		] );

		$this->assertWPError( $result );
		$this->assertSame( 'aicx_missing_source_identity', $result->get_error_code() );
	}

	/**
	 * aicx_upsert_context requires source_type specifically.
	 */
	public function test_upsert_context_requires_source_type(): void {
		$result = aicx_upsert_context( [
			'title'       => 'No Type',
			'content_raw' => 'Missing source_type.',
			'source_ref'  => 'ref-123',
		] );

		$this->assertWPError( $result );
		$this->assertSame( 'aicx_missing_source_identity', $result->get_error_code() );
	}

	/**
	 * aicx_upsert_context requires source_ref specifically.
	 */
	public function test_upsert_context_requires_source_ref(): void {
		$result = aicx_upsert_context( [
			'title'       => 'No Ref',
			'content_raw' => 'Missing source_ref.',
			'source_type' => 'test',
		] );

		$this->assertWPError( $result );
		$this->assertSame( 'aicx_missing_source_identity', $result->get_error_code() );
	}

	/**
	 * aicx_upsert_context delegates to repository and returns an ID.
	 */
	public function test_upsert_context_delegates_to_repository(): void {
		$result = aicx_upsert_context( [
			'title'       => 'Upsert Test',
			'content_raw' => 'Upsert delegation check.',
			'source_type' => 'test',
			'source_ref'  => 'upsert-1',
		] );

		$this->assertIsInt( $result );
		$this->assertGreaterThan( 0, $result );
	}

	/**
	 * aicx_upsert_context fires the aicx_context_upserted action on success.
	 */
	public function test_upsert_context_fires_action_on_success(): void {
		$fired    = false;
		$callback = static function () use ( &$fired ): void {
			$fired = true;
		};

		add_action( 'aicx_context_upserted', $callback );

		aicx_upsert_context( [
			'title'       => 'Upsert Hook Test',
			'content_raw' => 'Testing upsert hook.',
			'source_type' => 'test',
			'source_ref'  => 'upsert-hook-1',
		] );

		remove_action( 'aicx_context_upserted', $callback );

		$this->assertTrue( $fired );
	}

	/**
	 * aicx_update_context delegates to Repository::update and returns true.
	 */
	public function test_update_context_delegates_to_repository(): void {
		$id = aicx_register_context( [
			'title'       => 'Update Target',
			'content_raw' => 'Will be updated.',
		] );

		$result = aicx_update_context( $id, [
			'title' => 'Updated Title',
		] );

		$this->assertTrue( $result );
	}

	/**
	 * aicx_update_context returns WP_Error for nonexistent ID.
	 */
	public function test_update_context_returns_wp_error_for_missing_id(): void {
		$result = aicx_update_context( 999999, [
			'title' => 'Ghost',
		] );

		$this->assertWPError( $result );
	}

	/**
	 * aicx_update_context fires the aicx_context_updated action on success.
	 */
	public function test_update_context_fires_action_on_success(): void {
		$id = aicx_register_context( [
			'title'       => 'Hook Update Target',
			'content_raw' => 'Will be updated for hook test.',
		] );

		$fired     = false;
		$hook_id   = null;
		$callback  = static function ( int $item_id ) use ( &$fired, &$hook_id ): void {
			$fired   = true;
			$hook_id = $item_id;
		};

		add_action( 'aicx_context_updated', $callback, 10, 2 );

		aicx_update_context( $id, [ 'title' => 'Updated via Hook Test' ] );

		remove_action( 'aicx_context_updated', $callback, 10 );

		$this->assertTrue( $fired );
		$this->assertSame( $id, $hook_id );
	}

	/**
	 * aicx_find_context returns an array.
	 */
	public function test_find_context_returns_array(): void {
		$result = aicx_find_context( [
			'task_type'    => 'general',
			'content_depth' => 'compact',
		] );

		$this->assertIsArray( $result );
	}

	/**
	 * aicx_record_usage delegates to the usage logger.
	 */
	public function test_record_usage_returns_true(): void {
		$item_id = aicx_register_context( [
			'title'       => 'Usage Target',
			'content_raw' => 'Usage target content.',
		] );

		$result = aicx_record_usage( [
			'item_id'         => $item_id,
			'consumer_plugin' => 'test-plugin',
		] );

		$this->assertTrue( $result );
	}

	/**
	 * aicx_get_review_queue returns an array.
	 */
	public function test_get_review_queue_returns_array(): void {
		$result = aicx_get_review_queue();

		$this->assertIsArray( $result );
	}
}
