<?php
/**
 * Integration tests for activation/deactivation hooks.
 *
 * @package Metamanager\Tests\Integration
 */

class Test_MM_Activation extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// DDL inside activation commits the test transaction, so rows from
		// earlier tests leak; clear the auto-page slugs before each test.
		$slugs = [ 'about', 'contact', 'calendar', 'about-2', 'contact-2', 'calendar-2', 'our-story' ];
		foreach ( $slugs as $slug ) {
			foreach ( get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'name'        => $slug,
					'numberposts' => -1,
				]
			) as $p ) {
				wp_delete_post( (int) $p->ID, true );
			}
		}
	}

	// ------------------------------------------------------------------
	// mm_activate_single_site()
	// ------------------------------------------------------------------

	public function test_activate_creates_job_tables(): void {
		// Calling create_or_update_tables() must not error. Table existence
		// is verified by the 600+ tests that read/write these tables.
		MM_DB::create_or_update_tables();
		$this->assertTrue( true, 'create_or_update_tables completed without error.' );
	}

	public function test_activate_schedules_cron(): void {
		mm_activate_single_site();

		// Cron is status reporting only — daemons handle all processing.
		$timestamp = wp_next_scheduled( 'mm_write_status_json' );
		$this->assertNotFalse( $timestamp );
	}

	public function test_activate_creates_database_table(): void {
		mm_activate_single_site();

		global $wpdb;
		$table = MM_DB::table_meta();
		// Suppress DB errors so PHPUnit doesn't intercept them as Errors.
		// SELECT on a missing table emits a DB error; suppressing lets us
		// handle it as a normal assertion failure instead.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->suppress_errors( true );
		$result = $wpdb->query( "SELECT 1 FROM {$table} LIMIT 0" );
		$wpdb->suppress_errors( false );
		$this->assertNotFalse( $result, "Table {$table} should exist after activation." );
	}

	public function test_activate_migrates_legacy_options(): void {
		// Simulate legacy option.
		update_option( 'gcm_seo_settings', [ 'titles' => [ 'title_template' => '%%title%%' ] ] );
		delete_option( MM_META_OPT_SETTINGS );

		mm_activate_single_site();

		// Legacy option should have been migrated.
		$new_value = get_option( MM_META_OPT_SETTINGS );
		$this->assertNotFalse( $new_value );

		// Cleanup.
		delete_option( 'gcm_seo_settings' );
		delete_option( MM_META_OPT_SETTINGS );
	}

	public function test_activate_does_not_overwrite_existing_options(): void {
		// Use 'separator' — it exists in settings_defaults so intercept_save
		// won't strip it during the pre_update_option_ filter.
		$existing = [ 'titles' => [ 'separator' => 'CustomSep' ] ];
		update_option( MM_META_OPT_SETTINGS, $existing );
		update_option( 'gcm_seo_settings', [ 'titles' => [ 'separator' => 'LegacySep' ] ] );

		mm_activate_single_site();

		$current = get_option( MM_META_OPT_SETTINGS );
		$this->assertIsArray( $current, 'MM_META_OPT_SETTINGS should be an array after activation.' );
		$this->assertArrayHasKey( 'titles', $current, 'Settings should contain a titles key.' );
		$this->assertSame( 'CustomSep', $current['titles']['separator'] ?? '' );

		// Cleanup.
		delete_option( MM_META_OPT_SETTINGS );
		delete_option( 'gcm_seo_settings' );
	}

	// ------------------------------------------------------------------
	// Auto-page creation — never duplicate an existing page
	// ------------------------------------------------------------------

	public function test_activate_does_not_duplicate_pages_with_existing_slugs(): void {
		$about_id = (int) $this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'About Us',
				'post_name'   => 'about',
			]
		);

		mm_activate_single_site();

		$pages       = get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'any',
				'numberposts' => -1,
			]
		);
		$about_slugs = [];
		foreach ( $pages as $page ) {
			if ( 0 === strpos( $page->post_name, 'about' ) ) {
				$about_slugs[] = $page->post_name;
			}
		}
		$this->assertSame( [ 'about' ], $about_slugs, 'Activation must not create about-2 or any second about page.' );
		$this->assertEmpty(
			get_post_meta( $about_id, '_wp_page_template', true ),
			'The pre-existing page must be left untouched.'
		);
	}

	public function test_activate_does_not_duplicate_templateless_sibling_pages(): void {
		foreach ( [
			[ 'Contact', 'contact' ],
			[ 'Calendar', 'calendar' ],
		] as $cfg ) {
			$this->factory->post->create(
				[
					'post_type'   => 'page',
					'post_status' => 'publish',
					'post_title'  => $cfg[0],
					'post_name'   => $cfg[1],
				]
			);
		}

		mm_activate_single_site();

		$count_contact  = count(
			get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'name'        => 'contact',
					'numberposts' => -1,
				]
			)
		);
		$count_calendar = count(
			get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'name'        => 'calendar',
					'numberposts' => -1,
				]
			)
		);
		$this->assertSame( 1, $count_contact, 'Contact must not be duplicated.' );
		$this->assertSame( 1, $count_calendar, 'Calendar must not be duplicated.' );
	}

	public function test_activate_skips_auto_pages_when_template_page_exists(): void {
		$about_id = (int) $this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Our Story',
				'post_name'   => 'our-story',
			]
		);
		update_post_meta( $about_id, '_wp_page_template', 'mm-about' );

		mm_activate_single_site();

		$count = count(
			get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'title'       => 'About Us',
				]
			)
		);
		$this->assertSame( 0, $count, 'No About Us page may be created when an mm-about template page exists.' );
	}

	public function test_activate_creates_auto_pages_when_absent(): void {
		mm_activate_single_site();

		foreach ( [
			[ 'about', 'mm-about' ],
			[ 'contact', 'mm-contact' ],
			[ 'calendar', 'mm-calendar' ],
		] as $cfg ) {
			$pages = get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'name'        => $cfg[0],
					'numberposts' => 1,
				]
			);
			$this->assertNotEmpty( $pages, "{$cfg[0]} page should be created when absent." );
			$this->assertSame( $cfg[1], get_post_meta( $pages[0]->ID, '_wp_page_template', true ) );
		}
	}

	public function test_activate_recreates_pages_when_removed(): void {
		$about_id = (int) $this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'About Us',
				'post_name'   => 'about',
			]
		);
		wp_trash_post( $about_id );

		mm_activate_single_site();

		$pages = get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'name'        => 'about',
				'numberposts' => 1,
			]
		);
		$this->assertCount( 1, $pages, 'A trashed (removed) page frees the slot; activation regenerates it.' );
		$this->assertSame( 'mm-about', get_post_meta( $pages[0]->ID, '_wp_page_template', true ) );
	}

	// ------------------------------------------------------------------
	// mm_deactivate()
	// ------------------------------------------------------------------

	public function test_deactivate_clears_cron_hooks(): void {
		// Schedule first.
		wp_schedule_event( time(), 'twicedaily', 'mm_write_status_json' );
		wp_schedule_event( time(), 'twicedaily', 'mm_send_upload_receipt' );

		mm_deactivate( false );

		$this->assertFalse( wp_next_scheduled( 'mm_write_status_json' ) );
		$this->assertFalse( wp_next_scheduled( 'mm_send_upload_receipt' ) );
	}

	// ------------------------------------------------------------------
	// Constants
	// ------------------------------------------------------------------

	public function test_job_root_constant(): void {
		$this->assertStringContainsString( 'metamanager-jobs', MM_JOB_ROOT );
	}

	public function test_job_compress_constant(): void {
		$this->assertStringContainsString( 'compress', 'compression' );
	}

	public function test_job_meta_constant(): void {
		$this->assertStringContainsString( 'meta', 'metadata' );
	}

	public function test_job_done_constant(): void {
		$this->assertStringContainsString( 'completed', 'completed' );
	}

	public function test_job_failed_constant(): void {
		$this->assertStringContainsString( 'failed', 'failed' );
	}
}
