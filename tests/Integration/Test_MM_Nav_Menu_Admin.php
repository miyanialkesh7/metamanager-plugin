<?php
/**
 * Integration tests — MM_Nav_Menu_Admin archives box.
 *
 * The CPT Archives group must enumerate every public post type with an
 * archive and nav-menu visibility — not just the plugin's own schema CPTs —
 * so companion plugins (e.g. MetaManager Local Business) populate.
 *
 * @package Metamanager\Tests\Integration
 */

class Test_MM_Nav_Menu_Admin extends WP_UnitTestCase {

	public function test_archives_box_includes_companion_cpt_archives(): void {
		register_post_type(
			'mmx_companion',
			[
				'public'            => true,
				'has_archive'       => true,
				'show_in_nav_menus' => true,
				'labels'            => [ 'name' => 'Companion Listings' ],
			]
		);

		$admin = new MM_Nav_Menu_Admin();
		ob_start();
		$admin->render_archives_box();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'Companion Listings', $out );
		$this->assertStringContainsString( 'CPT Archives', $out );
	}

	public function test_archives_box_includes_schema_cpt_archives(): void {
		$admin = new MM_Nav_Menu_Admin();
		ob_start();
		$admin->render_archives_box();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'Destinations', $out );
	}

	public function test_archives_box_excludes_blog_from_cpt_group(): void {
		$admin = new MM_Nav_Menu_Admin();
		ob_start();
		$admin->render_archives_box();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'Blog Archive', $out );
	}

	public function test_archives_box_skips_types_hidden_from_nav_menus(): void {
		register_post_type(
			'mmx_hidden',
			[
				'public'            => false,
				'has_archive'       => true,
				'show_in_nav_menus' => false,
				'labels'            => [ 'name' => 'Hidden Archive Type' ],
			]
		);

		$admin = new MM_Nav_Menu_Admin();
		ob_start();
		$admin->render_archives_box();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( 'Hidden Archive Type', $out );
	}
}
