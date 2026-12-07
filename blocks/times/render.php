<?php
/**
 * The block on the site. WordPress gives $attributes.
 *
 * @package OpenIqamah
 */

defined( 'ABSPATH' ) || exit;

$openiqamah_html = OpenIqamah\Display::render( (int) ( $attributes['days'] ?? 1 ) );
if ( '' !== $openiqamah_html ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the wrapper's attributes come escaped, and Display escapes what it renders.
	echo '<div ' . get_block_wrapper_attributes() . '>' . $openiqamah_html . '</div>';
}
