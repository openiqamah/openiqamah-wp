<?php
/**
 * The editor script's dependencies, as WordPress reads them for block.json.
 *
 * @package OpenIqamah
 */

defined( 'ABSPATH' ) || exit;

return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
	'version'      => '0.2.0-dev',
);
