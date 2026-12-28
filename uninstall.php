<?php
/**
 * Uninstall Metamanager
 *
 * Runs when the plugin is deleted from "Plugins → Delete".
 * On single-site installs, data is removed only when the admin has opted in
 * via the "Remove all data on uninstall" setting.
 * On multisite networks, each blog's option is checked individually so only
 * sites that have opted in are cleaned up.
 *
 * @package Metamanager
 */

// WordPress sets this constant before running uninstall.php.  Any direct
// execution attempt is silently blocked.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// ---------------------------------------------------------------------------
// Helper: remove all data for the current blog / site context.
// ---------------------------------------------------------------------------

/**
 * Delete options, post meta, transients, and DB table for the current site.
 */
function _mm_uninstall_site(): void {
	global $wpdb;

	// Options registered by the plugin.
	$options = array(
		'mm_compress_level',
		'mm_notify_enabled',
		'mm_notify_email',
		'mm_delete_data_on_uninstall',
		'mm_api_disabled',
		'mm_api_allowed_ips',
		'mm_upload_notify_enabled',
		'mm_upload_notify_extra_email',
		'mm_failed_upload_notices',
		'mm_sitemap_media',
		'mm_sitemap_images',
		'mm_sitemap_video',
		'mm_sitemap_video_selfhosted',
		'mm_auto_provenance',
		'mm_meta_settings',
		'mm_meta_business',
		'mm_memory_limit_notice',
		'mm_cron_history',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Transients used by the plugin.
	delete_transient( 'mm_upload_batch' );

	// Exact post meta keys.
	$meta_keys = array(
		'mm_creator',
		'mm_creator_type',
		'mm_copyright',
		'mm_license',
		'mm_acquire_license_page',
		'mm_owner',
		'mm_headline',
		'mm_credit',
		'mm_keywords',
		'mm_date_created',
		'mm_location_city',
		'mm_location_state',
		'mm_location_country',
		'mm_rating',
		'mm_gps_lat',
		'mm_gps_lon',
		'mm_gps_alt',
		'mm_duration',
		'mm_verify_discrepancies',
		'mm_verified_at',
		'mm_meta_synced',
		'mm_schema_fields',
		'mm_breadcrumb_label',
	);
	foreach ( $meta_keys as $key ) {
		delete_post_meta_by_key( $key );
	}

	// Metadata subsystem keys (post, term, and user scopes).
	delete_post_meta_by_key( '_mm_meta' );
	// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_delete_meta -- Bulk uninstall cleanup across all terms/users.
	delete_metadata( 'term', 0, '_mm_meta', '', true );
	// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_delete_meta -- Bulk uninstall cleanup across all users.
	delete_metadata( 'user', 0, '_mm_meta', '', true );
	delete_post_meta_by_key( '_mm_wc_product_id' );

	// Drop the plugin DB tables (three queue tables + history + links).
	$queue_tables = [
		$wpdb->prefix . 'mm_webp_queue',
		$wpdb->prefix . 'mm_compress_queue',
		$wpdb->prefix . 'mm_meta_queue',
		$wpdb->prefix . 'metamanager_jobs', // legacy name, in case it exists
	];
	foreach ( $queue_tables as $qt ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( "DROP TABLE IF EXISTS `{$qt}`" );
	}

	$history_table = $wpdb->prefix . 'mm_meta_history';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$wpdb->query( "DROP TABLE IF EXISTS `{$history_table}`" );

	$links_table = $wpdb->prefix . 'mm_meta_links';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$wpdb->query( "DROP TABLE IF EXISTS `{$links_table}`" );
}

// ---------------------------------------------------------------------------
// Multisite: check option per-site; only clean up consenting sites.
// Single-site: check option once and proceed or bail.
// ---------------------------------------------------------------------------

$job_root    = WP_CONTENT_DIR . '/metamanager-jobs';
$any_deleted = false;

if ( is_multisite() ) {
	$sites = get_sites( array( 'number' => 0 ) );
	foreach ( $sites as $site ) {
		switch_to_blog( (int) $site->blog_id );
		if ( get_option( 'mm_delete_data_on_uninstall' ) ) {
			_mm_uninstall_site();
			$any_deleted = true;
		}
		restore_current_blog();
	}
} else {
	// Single-site: bail early if the admin chose to keep data.
	if ( ! get_option( 'mm_delete_data_on_uninstall' ) ) {
		return;
	}
	_mm_uninstall_site();
	$any_deleted = true;
}

if ( ! $any_deleted ) {
	return;
}

// ---------------------------------------------------------------------------
// Remove the shared job queue directory tree (outside wp-content is unlikely;
// WP_CONTENT_DIR is always available when uninstall.php runs).
// ---------------------------------------------------------------------------

/**
 * Recursively delete a directory and all its contents.
 * Uses wp_delete_file() for individual files so WordPress hooks are honoured.
 *
 * @param string $dir Absolute path to directory.
 */
function _mm_rmdir_recursive( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $items as $item ) {
		if ( $item->isDir() ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WP_Filesystem has no recursive rmdir equivalent
			rmdir( $item->getRealPath() );
		} else {
			wp_delete_file( $item->getRealPath() );
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WP_Filesystem has no recursive rmdir equivalent
	rmdir( $dir );
}

_mm_rmdir_recursive( $job_root );

// ---------------------------------------------------------------------------
// Clear the cron event (may still be registered if plugin was not deactivated
// before deletion).
// ---------------------------------------------------------------------------

wp_clear_scheduled_hook( 'mm_import_completed_jobs' );
wp_clear_scheduled_hook( 'mm_write_status_json' );
wp_clear_scheduled_hook( 'mm_send_upload_receipt' );
wp_clear_scheduled_hook( 'mm_meta_check_links' );
wp_clear_scheduled_hook( 'mm_meta_sitemap_ping' );
