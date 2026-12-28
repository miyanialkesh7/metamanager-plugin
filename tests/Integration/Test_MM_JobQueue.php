<?php
/**
 * Integration tests for MM_JobQueue.
 *
 * Covers: job row creation, duplicate detection for compression jobs,
 * metadata job queuing order, and queue cleanup on attachment delete.
 *
 * Tests use a temporary job queue directory (isolated via MM_JOB_* constants
 * defined in tests/bootstrap.php) and clean up files after each test.
 *
 * @package Metamanager\Tests\Integration
 */

defined( 'ABSPATH' ) || exit;

class Test_MM_JobQueue extends WP_UnitTestCase {

	/** Absolute paths of temporary media files created during a test. */
	private array $tmp_files = [];

	// -----------------------------------------------------------------------
	// Setup / teardown
	// -----------------------------------------------------------------------

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		// Create the jobs table (Test_MM_DB drops it after its own class runs).
		MM_DB::create_or_update_tables();
		// Ensure all queue directories exist for the test run.
		foreach ( [ 'compression', 'metadata', 'completed', 'failed' ] as $dir ) {
			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test setup, WP_Filesystem not available
			}
		}
	}

	public function tear_down(): void {
		// Remove all job rows written during the test.
		foreach ( [ 'compression', 'metadata', 'completed', 'failed' ] as $dir ) {
			foreach ( [ 'compression', 'metadata', 'webp' ] as $type ) {
				global $wpdb;
				$wpdb->query( 'DELETE FROM ' . MM_DB::table_for( $type ) );
			}
		}
		// Remove temporary media files created by create_tmp_attachment().
		foreach ( $this->tmp_files as $file ) {
			wp_delete_file( $file );
		}
		$this->tmp_files = [];
		parent::tear_down();
	}

	public static function tear_down_after_class(): void {
		MM_DB::drop_table();
		// Remove the test job queue root directory tree.
		if ( is_dir( MM_JOB_ROOT ) ) {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( MM_JOB_ROOT, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $items as $item ) {
				$item->isDir() ? rmdir( $item->getRealPath() ) : wp_delete_file( $item->getRealPath() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
			rmdir( MM_JOB_ROOT ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		parent::tear_down_after_class();
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/**
	 * * Count job rows in a queue table.
	 *
	 * @param  string $dir Queue directory path.
	 * @return int
	 */
	private function count_jobs( string $type ): int {
		return MM_DB::count_by_status( $type, 'pending' );
	}

	/**
	 * Create a real media file in the WP uploads dir and register it as a
	 * WordPress attachment.  Using a real file means file_exists() passes
	 * inside enqueue_all_sizes() and on_upload().
	 *
	 * @param  string $mime MIME type for the attachment (default image/jpeg).
	 * @return array{ 0: int, 1: string } [attachment_id, absolute file path]
	 */
	private function create_tmp_attachment( string $mime = 'image/jpeg' ): array {
		$ext = match ( $mime ) {
			'image/jpeg', 'image/jpg' => 'jpg',
			'image/png'               => 'png',
			'image/gif'               => 'gif',
			'video/mp4'               => 'mp4',
			'audio/mpeg'              => 'mp3',
			default                   => explode( '/', $mime )[1] ?? 'bin',
		};

		// Write to the system temp dir — always writable by the test-runner user.
		// get_attached_file() returns absolute paths (starting with '/') as-is
		// without prepending the WP uploads dir, so file_exists() passes inside
		// enqueue_all_sizes() and on_upload().
		$file_path = sys_get_temp_dir() . '/mm_test_' . uniqid() . '.' . $ext;

		// Write a minimal placeholder file so file_exists() passes.
		file_put_contents( $file_path, str_repeat( "\x00", 64 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$attachment_id = $this->factory->attachment->create( [ 'post_mime_type' => $mime ] );

		// Store the absolute path so get_attached_file() resolves it directly.
		update_post_meta( $attachment_id, '_wp_attached_file', $file_path );

		$this->tmp_files[] = $file_path;

		return [ $attachment_id, $file_path ];
	}

	// -----------------------------------------------------------------------
	// Queue creation
	// -----------------------------------------------------------------------

	public function test_write_compression_job_creates_file(): void {
		$attachment_id = $this->factory->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );

		MM_Job_Queue::write_job( 'compression', $attachment_id, '/tmp/photo.jpg', 'full' );

		$this->assertSame( 1, $this->count_jobs( 'compression' ) );
	}

	public function test_write_metadata_job_creates_file(): void {
		$attachment_id = $this->factory->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );

		MM_Job_Queue::write_job( 'metadata', $attachment_id, '/tmp/photo.jpg', 'full' );

		$this->assertSame( 1, $this->count_jobs( 'metadata' ) );
	}

	// -----------------------------------------------------------------------
	// No silent suppression — all jobs are written (rule 18)
	// -----------------------------------------------------------------------

	public function test_duplicate_compression_job_is_written(): void {
		$attachment_id = $this->factory->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );

		$result1 = MM_Job_Queue::write_job( 'compression', $attachment_id, '/tmp/photo.jpg', 'full' );
		$result2 = MM_Job_Queue::write_job( 'compression', $attachment_id, '/tmp/photo.jpg', 'full' );

		// Both jobs are written — no silent suppression (rule 18).
		$this->assertSame( 'written', $result1 );
		$this->assertSame( 'written', $result2 );
		$this->assertSame( 2, $this->count_jobs( 'compression' ) );
	}

	public function test_different_sizes_are_not_duplicates(): void {
		$attachment_id = $this->factory->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );

		$result_full  = MM_Job_Queue::write_job( 'compression', $attachment_id, '/tmp/photo.jpg', 'full' );
		$result_thumb = MM_Job_Queue::write_job( 'compression', $attachment_id, '/tmp/photo-thumb.jpg', 'thumbnail' );

		$this->assertSame( 'written', $result_full );
		$this->assertSame( 'written', $result_thumb );
		$this->assertSame( 2, $this->count_jobs( 'compression' ) );
	}

	// -----------------------------------------------------------------------
	// Cleanup on attachment delete
	// -----------------------------------------------------------------------

	public function test_on_delete_attachment_removes_pending_jobs(): void {
		$attachment_id = $this->factory->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );

		MM_Job_Queue::write_job( 'compression', $attachment_id, '/tmp/photo.jpg', 'full' );
		MM_Job_Queue::write_job( 'metadata', $attachment_id, '/tmp/photo.jpg', 'full' );

		$this->assertSame( 1, $this->count_jobs( 'compression' ) );
		$this->assertSame( 1, $this->count_jobs( 'metadata' ) );

		MM_Job_Queue::on_delete_attachment( $attachment_id );

		$this->assertSame( 0, $this->count_jobs( 'compression' ) );
		$this->assertSame( 0, $this->count_jobs( 'metadata' ) );
	}

	// -----------------------------------------------------------------------
	// Upload hook — on_upload(): fresh upload vs. thumbnail regeneration
	//
	// Fresh upload:   reads embedded metadata into WP, then queues BOTH
	// compression and metadata-embedding jobs.
	// Regeneration:   skips metadata import (preserves user edits), queues
	// only compression for the new/changed sizes.
	// -----------------------------------------------------------------------

	public function test_on_upload_fresh_image_queues_both_job_types(): void {
		// Import job requires ExifTool; skip if not available in CI.
		if ( ! MM_Status::exiftool_available() ) {
			$this->markTestSkipped( 'ExifTool is not available.' );
		}

		[ $attachment_id ] = $this->create_tmp_attachment( 'image/jpeg' );

		// No completed jobs in DB → treated as a fresh upload.
		MM_Job_Queue::on_upload( [], $attachment_id );

		$this->assertSame(
			1,
			$this->count_jobs( 'compression' ),
			'Fresh image upload must queue a compression job.'
		);
		$this->assertSame(
			0,
			$this->count_jobs( 'webp' ),
			'Uploads never queue WebP — generation runs only from the Media Processing page.'
		);
		$this->assertSame(
			1,
			$this->count_jobs( 'metadata' ),
			'Fresh image upload must queue a metadata-embedding job.'
		);
	}

	public function test_on_upload_regeneration_queues_only_compression(): void {
		[ $attachment_id ] = $this->create_tmp_attachment( 'image/jpeg' );

		// Insert a completed DB row to simulate a previous run (thumbnail regen).
		MM_DB::log_pending_job(
			[
				'attachment_id' => $attachment_id,
				'image_name'    => 'test.jpg',
				'job_type'      => 'compression',
				'file_path'     => '/tmp/test.jpg',
				'size'          => 'full',
				'dimensions'    => '',
				'status'        => 'completed',
				'submitted_at'  => current_time( 'mysql' ),
				'completed_at'  => current_time( 'mysql' ),
			]
		);

		// The product's regeneration signal is the META_SYNCED flag: an
		// already-synced attachment being re-uploaded is a regeneration
		// (compression only — metadata must not clobber user edits).
		update_post_meta( $attachment_id, MM_Metadata::META_SYNCED, '1' );
		MM_Job_Queue::on_upload( [], $attachment_id );

		$this->assertSame(
			1,
			$this->count_jobs( 'compression' ),
			'Thumbnail regeneration must re-queue compression.'
		);
		$this->assertSame(
			0,
			$this->count_jobs( 'webp' ),
			'Thumbnail regeneration must NOT queue WebP — generation runs only from the Media Processing page.'
		);
		$this->assertSame(
			0,
			$this->count_jobs( 'metadata' ),
			'Thumbnail regeneration must NOT queue metadata (preserves user edits).'
		);
	}

	// -----------------------------------------------------------------------
	// Two-way sync: editing metadata in WP queues a metadata-embedding job
	//
	// When a user edits title/description/creator/copyright/etc. in the
	// Media Library, on_fields_save() must queue a metadata-embedding job so
	// the daemon writes the new values back into the image file.
	// -----------------------------------------------------------------------

	public function test_on_fields_save_queues_metadata_job_not_compression(): void {
		[ $attachment_id ] = $this->create_tmp_attachment( 'image/jpeg' );

		MM_Metadata::on_fields_save( [ 'ID' => $attachment_id ], [] );

		$this->assertGreaterThan(
			0,
			$this->count_jobs( 'metadata' ),
			'Editing attachment fields must queue a metadata-embedding job.'
		);
		$this->assertSame(
			0,
			$this->count_jobs( 'compression' ),
			'Editing attachment fields must NOT queue a compression job.'
		);
	}

	// -----------------------------------------------------------------------
	// Scan path: enqueue_all_sizes with type='both' produces both job types
	//
	// ajax_scan_library() now calls enqueue_all_sizes('both') for each
	// unsynced image — this test verifies that contract holds so scans and
	// uploads follow the same full pipeline.
	// -----------------------------------------------------------------------

	public function test_scan_enqueues_both_job_types_for_image(): void {
		[ $attachment_id ] = $this->create_tmp_attachment( 'image/jpeg' );

		MM_Job_Queue::enqueue_all_sizes( $attachment_id, [], 'both', [ 'trigger' => 'scan' ] );

		$this->assertSame(
			1,
			$this->count_jobs( 'compression' ),
			'Library scan must queue a compression job for an image.'
		);
		$this->assertSame(
			1,
			$this->count_jobs( 'metadata' ),
			'Library scan must queue a metadata-embedding job for an image.'
		);
	}

	// -----------------------------------------------------------------------
	// Marker 7: WebP upload flow — no recursive queuing
	// -----------------------------------------------------------------------

	public function test_webp_upload_queues_metadata_only(): void {
		[ $attachment_id ] = $this->create_tmp_attachment( 'image/webp' );
		MM_Job_Queue::on_upload( [], $attachment_id );
		// WebP is already optimal from the webp daemon — cascade queues metadata only.
		$this->assertSame(
			0,
			$this->count_jobs( 'compression' ),
			'WebP must NOT get compression (already optimal from daemon).'
		);
		$this->assertGreaterThanOrEqual(
			1,
			$this->count_jobs( 'metadata' ),
			'WebP must get metadata jobs.'
		);
	}

	public function test_jpeg_upload_queues_compression_only(): void {
		[ $attachment_id ] = $this->create_tmp_attachment( 'image/jpeg' );
		MM_Job_Queue::on_upload( [], $attachment_id );
		$this->assertSame(
			1,
			$this->count_jobs( 'compression' ),
			'JPEG must get compression job.'
		);
		$this->assertSame(
			0,
			$this->count_jobs( 'webp' ),
			'JPEG must NOT get WebP jobs on upload — Media Processing page only.'
		);
	}
}
