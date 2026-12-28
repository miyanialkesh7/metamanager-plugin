<?php
/**
 * Integration tests — legacy settings shape normalization on load.
 *
 * Older plugin versions stored sitemap.post_types as a list of slugs and
 * sitemap.html_sitemap as a boolean. MM_Site_Settings must normalize both
 * shapes so stored CPT selections survive the defaults merge.
 *
 * @package Metamanager\Tests\Integration
 */

class Test_MM_Site_Settings_Legacy_Shape extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( MM_META_OPT_SETTINGS );
		MM_Site_Settings::reset_instance();
		parent::tear_down();
	}

	private function fresh_settings(): MM_Site_Settings {
		MM_Site_Settings::reset_instance();
		return MM_Site_Settings::get_instance();
	}

	public function test_legacy_list_post_types_normalizes_to_map(): void {
		update_option(
			MM_META_OPT_SETTINGS,
			[
				'_seed'   => 1,
				'sitemap' => [
					'post_types' => [ 'post', 'page', 'mm_destination' ],
				],
			]
		);

		$settings = $this->fresh_settings();
		$pts      = $settings->get( 'sitemap.post_types', [] );

		$this->assertIsArray( $pts );
		$this->assertTrue( $pts['post'] ?? false );
		$this->assertTrue( $pts['page'] ?? false );
		$this->assertTrue( $pts['mm_destination'] ?? false );
		$this->assertArrayNotHasKey( 0, $pts );
	}

	public function test_legacy_bool_html_sitemap_normalizes_to_array(): void {
		update_option(
			MM_META_OPT_SETTINGS,
			[
				'_seed'   => 1,
				'sitemap' => [
					'html_sitemap' => true,
				],
			]
		);

		$settings = $this->fresh_settings();
		$hs       = $settings->get( 'sitemap.html_sitemap', [] );

		$this->assertIsArray( $hs );
		$this->assertTrue( $hs['enabled'] ?? false );
		$this->assertArrayHasKey( 'post_types', $hs );
		$this->assertIsArray( $hs['post_types'] );
	}

	public function test_legacy_false_bool_html_sitemap_normalizes_disabled(): void {
		update_option(
			MM_META_OPT_SETTINGS,
			[
				'_seed'   => 1,
				'sitemap' => [
					'html_sitemap' => false,
				],
			]
		);

		$settings = $this->fresh_settings();
		$hs       = $settings->get( 'sitemap.html_sitemap', [] );

		$this->assertIsArray( $hs );
		$this->assertFalse( $hs['enabled'] ?? true );
	}

	public function test_map_post_types_pass_through_unmodified(): void {
		update_option(
			MM_META_OPT_SETTINGS,
			[
				'_seed'   => 1,
				'sitemap' => [
					'post_types' => [
						'post'     => true,
						'page'     => false,
						'oua_food' => true,
					],
				],
			]
		);

		$settings = $this->fresh_settings();
		$pts      = $settings->get( 'sitemap.post_types', [] );

		$this->assertTrue( $pts['post'] ?? false );
		$this->assertFalse( $pts['page'] ?? true );
		$this->assertTrue( $pts['oua_food'] ?? false );
	}

	public function test_legacy_list_preserves_explicit_map_false(): void {
		update_option(
			MM_META_OPT_SETTINGS,
			[
				'_seed'   => 1,
				'sitemap' => [
					'post_types' => [ 'post', 'mm_destination' ],
				],
			]
		);

		$settings = $this->fresh_settings();
		$pts      = $settings->get( 'sitemap.post_types', [] );

		$this->assertArrayNotHasKey( 0, $pts );
		$this->assertContains( 'mm_destination', array_keys( $pts ) );
	}
}
