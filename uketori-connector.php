<?php
/**
 * Plugin Name: Uketori Connector
 * Description: Connect existing WordPress forms to Uketori and place Uketori forms in the block editor.
 * Version: 1.0.2
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Uketori
 * Author URI: https://uketori.app/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: uketori-connector
 */

namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.2';
const PLUGIN_FILE = __FILE__;

foreach ( array(
	'class-api-client', 'class-dispatcher', 'class-sync-manager', 'class-admin-page', 'class-embed',
	'adapters/interface-adapter', 'adapters/class-adapter-cf7', 'adapters/class-adapter-elementor',
	'adapters/class-adapter-wpforms', 'adapters/class-adapter-gravity', 'adapters/class-adapter-ninja',
	'adapters/class-adapter-mw-wp-form', 'adapters/class-adapter-snow-monkey', 'class-plugin',
) as $uketori_connector_file ) {
	require_once __DIR__ . '/includes/' . $uketori_connector_file . '.php';
}
unset( $uketori_connector_file );

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
