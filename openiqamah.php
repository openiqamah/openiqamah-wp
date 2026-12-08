<?php
/**
 * Plugin Name:       Open Iqamah
 * Plugin URI:        https://openiqamah.org/
 * Description:       Publishes your masjid's iqamah times as an Open Iqamah feed, so that apps, screens and other websites can show them, and shows them on your site with a block or the [openiqamah] shortcode.
 * Version:           0.2.0-dev
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Open Iqamah
 * Author URI:        https://openiqamah.org/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain:       openiqamah
 *
 * @package OpenIqamah
 */

defined( 'ABSPATH' ) || exit;

define( 'OPENIQAMAH_FILE', __FILE__ );

foreach ( array( 'Text', 'Times', 'Sun', 'Csv', 'Settings', 'Feed', 'Plugin', 'Health', 'Admin', 'Display' ) as $openiqamah_class ) {
	require_once __DIR__ . "/includes/$openiqamah_class.php";
}
unset( $openiqamah_class );

register_activation_hook( __FILE__, array( OpenIqamah\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( OpenIqamah\Plugin::class, 'deactivate' ) );
OpenIqamah\Plugin::boot();
