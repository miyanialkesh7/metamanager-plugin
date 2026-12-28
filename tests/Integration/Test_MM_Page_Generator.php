<?php
/**
 * Integration tests — MM_Page_Generator::ensure_pages() and the regeneration
 * admin endpoints. The auto-pages (About/Contact/Calendar) are created when
 * missing and NEVER duplicated: any existing page owning the slug or path is
 * left untouched.
 *
 * @package Metamanager\Tests\Integration
 */

class Test_MM_Page_Generator extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'get_wp_die_handler' ] );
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
		wp_set_current_user( 1 );
	}

	private function run_ajax_regen( string $template ): array {
		$_POST['nonce']       = wp_create_nonce( 'mm_regenerate_page' );
		$_REQUEST['nonce']    = $_POST['nonce'];
		$_POST['template']    = $template;
		$_REQUEST['template'] = $template;
		ob_start();
		try {
			MM_Page_Generator::ajax_regenerate();
		} catch ( \WPDieException $e ) {
			// wp_send_json terminates through wp_die in tests.
		}
		$out     = ob_get_clean();
		$decoded = json_decode( $out, true );
		$this->assertIsArray( $decoded, "ajax_regenerate must return JSON, got: $out" );
		return $decoded;
	}

	private function run_tools_action( string $action, string $template = '' ): array {
		$_POST['_nonce']          = wp_create_nonce( 'mm_meta_tools_nonce' );
		$_REQUEST['_nonce']       = $_POST['_nonce'];
		$_POST['tools_action']    = $action;
		$_REQUEST['tools_action'] = $action;
		if ( '' !== $template ) {
			$_POST['template']    = $template;
			$_REQUEST['template'] = $template;
		}
		ob_start();
		try {
			( new MM_Metadata_Admin( MM_Site_Settings::get_instance() ) )->ajax_tools_action();
		} catch ( \WPDieException $e ) {
			// wp_send_json terminates through wp_die in tests.
		}
		$out     = ob_get_clean();
		$decoded = json_decode( $out, true );
		$this->assertIsArray( $decoded, "tools action must return JSON, got: $out" );
		return $decoded;
	}

	private function page_count(): int {
		return count(
			get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'numberposts' => -1,
				]
			)
		);
	}

	public function test_ensure_pages_creates_all_when_absent(): void {
		$result = MM_Page_Generator::ensure_pages();

		foreach ( [ 'about', 'contact', 'calendar' ] as $slug ) {
			$pages = get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'name'        => $slug,
					'numberposts' => 1,
				]
			);
			$this->assertNotEmpty( $pages, "$slug should be created when absent." );
		}
		$this->assertCount( 3, $result, 'ensure_pages reports one entry per template.' );
	}

	public function test_ensure_pages_never_duplicates_slug_pages(): void {
		$about_id = (int) $this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'About Us',
				'post_name'   => 'about',
			]
		);
		$before   = $this->page_count();

		$result = MM_Page_Generator::ensure_pages();

		$this->assertSame( $before + 2, $this->page_count(), 'Only contact and calendar may be created; about exists.' );
		$this->assertEmpty(
			get_post_meta( $about_id, '_wp_page_template', true ),
			'The pre-existing page must be left untouched — no template forced onto it.'
		);
		$this->assertSame( [ 'mm-about' => $about_id ], [ 'mm-about' => $result['mm-about'] ] );
	}

	public function test_ensure_pages_skips_when_template_page_exists(): void {
		$about_id = (int) $this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Our Story',
				'post_name'   => 'our-story',
			]
		);
		update_post_meta( $about_id, '_wp_page_template', 'mm-about' );
		$before = $this->page_count();

		$result = MM_Page_Generator::ensure_pages();

		$this->assertSame( $before + 2, $this->page_count() );
		$this->assertSame( $about_id, $result['mm-about'] );
	}

	public function test_ajax_regenerate_creates_missing_page(): void {
		$decoded = $this->run_ajax_regen( 'mm-about' );

		$this->assertTrue( $decoded['success'] ?? false, 'Missing page must be created, not rejected.' );
		$pages = get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'any',
				'name'        => 'about',
				'numberposts' => 1,
			]
		);
		$this->assertCount( 1, $pages );
		$this->assertSame( 'mm-about', get_post_meta( $pages[0]->ID, '_wp_page_template', true ) );
	}

	public function test_ajax_regenerate_never_duplicates_existing_pages(): void {
		$about_id = (int) $this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'About Us',
				'post_name'   => 'about',
			]
		);

		$decoded = $this->run_ajax_regen( 'mm-about' );

		$this->assertTrue( $decoded['success'] ?? false );
		$this->assertSame( 1, $this->page_count(), 'Regenerate must never create a second page.' );
		$this->assertEmpty(
			get_post_meta( $about_id, '_wp_page_template', true ),
			'The existing page must not be modified.'
		);
	}

	public function test_tools_action_ensure_site_pages_creates_missing_and_respects_existing(): void {
		$this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Contact',
				'post_name'   => 'contact',
			]
		);

		$decoded = $this->run_tools_action( 'ensure_site_pages' );

		$this->assertTrue( $decoded['success'] ?? false );
		$about   = get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'any',
				'name'        => 'about',
				'numberposts' => 1,
			]
		);
		$contact = get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'any',
				'name'        => 'contact',
				'numberposts' => -1,
			]
		);
		$this->assertCount( 1, $about, 'About must be generated.' );
		$this->assertCount( 1, $contact, 'Existing contact page must not be duplicated.' );
	}

	public function test_tools_action_regenerate_page_creates_missing_page(): void {
		$decoded = $this->run_tools_action( 'regenerate_page', 'mm-calendar' );

		$this->assertTrue( $decoded['success'] ?? false );
		$pages = get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'any',
				'name'        => 'calendar',
				'numberposts' => 1,
			]
		);
		$this->assertCount( 1, $pages );
	}

	public function test_tools_action_rejects_unknown_template(): void {
		$decoded = $this->run_tools_action( 'regenerate_page', 'mm-bogus' );
		$this->assertNotTrue( $decoded['success'] ?? false );
	}
}
