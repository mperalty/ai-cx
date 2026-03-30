<?php
/**
 * Integration tests for the public PHP API lifecycle.
 *
 * Tests register, upsert, and update flows through the full stack.
 *
 * @package AI_Context_Registry
 */

class Test_Functions_Lifecycle extends WP_UnitTestCase {

	/**
	 * Full register -> read-back lifecycle.
	 */
	public function test_register_creates_retrievable_item(): void {
		$id = aicx_register_context( [
			'title'       => 'Lifecycle Item',
			'content_raw' => 'Full lifecycle content.',
			'source_type' => 'test',
			'source_ref'  => 'lifecycle-1',
			'sensitivity' => 'public',
			'task_types'  => [ 'general' ],
			'domains'     => [ 'testing' ],
			'audiences'   => [ 'developer' ],
		] );

		$this->assertIsInt( $id );

		// Verify the item exists in the repository.
		$plugin = \AICX\Plugin::instance();
		$item   = $plugin->get_repository()->get( $id );

		$this->assertNotNull( $item );
		$this->assertSame( 'Lifecycle Item', $item['title'] );
		$this->assertSame( 'public', $item['sensitivity'] );
		$this->assertContains( 'general', $item['task_types'] ?? [] );
		$this->assertContains( 'testing', $item['domains'] ?? [] );
		$this->assertContains( 'developer', $item['audiences'] ?? [] );
	}

	/**
	 * Upsert creates a new item when no match exists.
	 */
	public function test_upsert_creates_new_item(): void {
		$id = aicx_upsert_context( [
			'title'       => 'Upsert New',
			'content_raw' => 'Created via upsert.',
			'source_type' => 'test',
			'source_ref'  => 'upsert-new-1',
		] );

		$this->assertIsInt( $id );

		$plugin = \AICX\Plugin::instance();
		$item   = $plugin->get_repository()->get( $id );

		$this->assertNotNull( $item );
		$this->assertSame( 'Upsert New', $item['title'] );
	}

	/**
	 * Upsert updates existing item on second call with same source identity.
	 */
	public function test_upsert_updates_existing_item(): void {
		$first_id = aicx_upsert_context( [
			'title'       => 'Original Title',
			'content_raw' => 'Original content.',
			'source_type' => 'test',
			'source_ref'  => 'upsert-update-1',
		] );

		$second_id = aicx_upsert_context( [
			'title'       => 'Updated Title',
			'content_raw' => 'Updated content.',
			'source_type' => 'test',
			'source_ref'  => 'upsert-update-1',
		] );

		$this->assertSame( $first_id, $second_id, 'Upsert should return the same ID for the same source identity.' );

		$plugin = \AICX\Plugin::instance();
		$item   = $plugin->get_repository()->get( $second_id );

		$this->assertSame( 'Updated Title', $item['title'] );
		$this->assertStringContainsString( 'Updated content', $item['content_raw'] );
	}

	/**
	 * Update modifies an existing item's fields.
	 */
	public function test_update_modifies_existing_item(): void {
		$id = aicx_register_context( [
			'title'       => 'Before Update',
			'content_raw' => 'Content before update.',
			'domains'     => [ 'original' ],
		] );

		$result = aicx_update_context( $id, [
			'title'   => 'After Update',
			'domains' => [ 'modified' ],
		] );

		$this->assertTrue( $result );

		$plugin = \AICX\Plugin::instance();
		$item   = $plugin->get_repository()->get( $id );

		$this->assertSame( 'After Update', $item['title'] );
		$this->assertContains( 'modified', $item['domains'] ?? [] );
	}

	/**
	 * Full lifecycle: register -> update -> verify changes persist.
	 */
	public function test_full_register_update_lifecycle(): void {
		// Register.
		$id = aicx_register_context( [
			'title'          => 'Full Lifecycle',
			'content_raw'    => 'Step one content.',
			'freshness_class' => 'evergreen',
			'sensitivity'    => 'internal',
			'manual_priority' => 8,
		] );

		$this->assertIsInt( $id );

		// Update content.
		$updated = aicx_update_context( $id, [
			'content_raw'    => 'Step two content.',
			'manual_priority' => 3,
		] );

		$this->assertTrue( $updated );

		// Verify final state.
		$plugin = \AICX\Plugin::instance();
		$item   = $plugin->get_repository()->get( $id );

		$this->assertSame( 'Full Lifecycle', $item['title'] );
		$this->assertStringContainsString( 'Step two content', $item['content_raw'] );
		$this->assertSame( 'internal', $item['sensitivity'] );
		$this->assertEquals( 3, $item['manual_priority'] );
	}

	/**
	 * All three action hooks fire in a register -> upsert -> update sequence.
	 */
	public function test_all_hooks_fire_in_sequence(): void {
		$events = [];

		add_action( 'aicx_context_registered', static function ( int $id ) use ( &$events ): void {
			$events[] = "registered:$id";
		} );
		add_action( 'aicx_context_upserted', static function ( int $id ) use ( &$events ): void {
			$events[] = "upserted:$id";
		} );
		add_action( 'aicx_context_updated', static function ( int $id ) use ( &$events ): void {
			$events[] = "updated:$id";
		} );

		// Register.
		$id = aicx_register_context( [
			'title'       => 'Hook Sequence',
			'content_raw' => 'Tracking hooks.',
			'source_type' => 'test',
			'source_ref'  => 'hook-seq-1',
		] );

		// Upsert (same source — should update).
		aicx_upsert_context( [
			'title'       => 'Hook Sequence Updated',
			'content_raw' => 'Tracking hooks updated.',
			'source_type' => 'test',
			'source_ref'  => 'hook-seq-1',
		] );

		// Update directly.
		aicx_update_context( $id, [
			'title' => 'Hook Sequence Final',
		] );

		$this->assertCount( 3, $events );
		$this->assertSame( "registered:$id", $events[0] );
		$this->assertSame( "upserted:$id", $events[1] );
		$this->assertSame( "updated:$id", $events[2] );
	}
}
