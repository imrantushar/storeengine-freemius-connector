<?php
/**
 * Plugin Name:     StoreEngine Freemius Connector
 * Plugin URI:      https://storeengine.pro
 * Description:     Move a Freemius customer base to StoreEngine. Fetches plans, customers, subscriptions and licenses, maps Freemius plans to StoreEngine prices, and keeps Freemius-billed subscriptions and licenses in sync through webhooks and a daily sync.
 * Version:         1.0.0
 * Author:          Kodezen
 * Author URI:      https://kodezen.com
 * License:         GPL-3.0+
 * License URI:     http://www.gnu.org/licenses/gpl-3.0.txt
 * Text Domain:     storeengine-freemius-connector
 * Domain Path:     /languages/
 *
 * Requires PHP:          7.4
 * Requires at least:     6.5
 * Requires Plugins:      storeengine
 *
 * @package StoreEngineFreemiusConnector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SE_FREEMIUS_CONNECTOR_VERSION', '1.0.0' );
define( 'SE_FREEMIUS_CONNECTOR_FILE', __FILE__ );
define( 'SE_FREEMIUS_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'SE_FREEMIUS_CONNECTOR_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register( static function ( string $class ): void {
	$prefix = 'StoreEngineFreemiusConnector\\';
	if ( 0 !== strpos( $class, $prefix ) ) {
		return;
	}

	$path = SE_FREEMIUS_CONNECTOR_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	if ( file_exists( $path ) ) {
		require_once $path;
	}
} );

// Tables only need $wpdb, so they can be created on activation even before StoreEngine boots.
register_activation_hook( __FILE__, [ \StoreEngineFreemiusConnector\Database::class, 'maybe_install' ] );
register_deactivation_hook( __FILE__, [ \StoreEngineFreemiusConnector\Connector::class, 'deactivate' ] );

// StoreEngine fires storeengine_loaded / StoreEngine Pro loads its addons on
// plugins_loaded (priority 10); boot after both so their classes are available.
add_action( 'plugins_loaded', [ \StoreEngineFreemiusConnector\Connector::class, 'boot' ], 20 );
add_action( 'init', static function () {
	load_plugin_textdomain( 'storeengine-freemius-connector', false, dirname( plugin_basename( SE_FREEMIUS_CONNECTOR_FILE ) ) . '/languages/' );
} );
