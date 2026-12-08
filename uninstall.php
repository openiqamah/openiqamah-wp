<?php
/**
 * Removes what the plugin stored, on every site of a network, and the feed file if it wrote one that nobody changed
 * since, and its lock file.
 *
 * @package OpenIqamah
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$openiqamah_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( 0 );
foreach ( $openiqamah_sites as $openiqamah_site ) {
	if ( $openiqamah_site ) {
		switch_to_blog( $openiqamah_site );
	}
	$openiqamah_written = get_option( 'openiqamah_static_file' );
	$openiqamah_path = is_array( $openiqamah_written ) && is_string( $openiqamah_written['path'] ?? null ) ? $openiqamah_written['path'] : '';
	if ( 'iqamah.json' === basename( $openiqamah_path ) && '.well-known' === basename( dirname( $openiqamah_path ) )
		&& is_string( $openiqamah_written['hash'] ?? null ) && is_file( $openiqamah_path ) && ! is_link( $openiqamah_path )
		&& hash_equals( $openiqamah_written['hash'], (string) hash_file( 'sha256', $openiqamah_path ) ) ) {
		wp_delete_file( $openiqamah_path );
	}
	foreach ( array( 'openiqamah_settings', 'openiqamah_imported', 'openiqamah_static_file' ) as $openiqamah_option ) {
		delete_option( $openiqamah_option );
	}
	delete_transient( 'openiqamah_rewrite_flushed' );
	$openiqamah_uploads = wp_upload_dir( null, false );
	if ( is_string( $openiqamah_uploads['basedir'] ?? null ) && is_file( $openiqamah_uploads['basedir'] . '/openiqamah.lock' ) ) {
		wp_delete_file( $openiqamah_uploads['basedir'] . '/openiqamah.lock' );
	}
	wp_clear_scheduled_hook( 'openiqamah_refresh' );
	if ( $openiqamah_site ) {
		restore_current_blog();
	}
}
