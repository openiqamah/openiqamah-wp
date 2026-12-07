<?php
/**
 * Removes what the plugin stored, and the feed file if it wrote one that nobody changed since.
 *
 * @package OpenIqamah
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$openiqamah_written = get_option( 'openiqamah_static_file' );
if ( is_array( $openiqamah_written ) && is_string( $openiqamah_written['path'] ?? null ) && is_string( $openiqamah_written['hash'] ?? null )
	&& is_file( $openiqamah_written['path'] ) && hash_equals( $openiqamah_written['hash'], (string) hash_file( 'sha256', $openiqamah_written['path'] ) ) ) {
	wp_delete_file( $openiqamah_written['path'] );
}
foreach ( array( 'openiqamah_settings', 'openiqamah_imported', 'openiqamah_static_file' ) as $openiqamah_option ) {
	delete_option( $openiqamah_option );
}
wp_clear_scheduled_hook( 'openiqamah_refresh' );
