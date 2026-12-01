<?php
/**
 * Admin bundle: registers the Freemius Connector page into StoreEngine's
 * admin app (the `storeengine.admin.pages` JS filter), like StoreEngine Pro.
 *
 * @package StoreEngineFreemiusConnector
 */

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Assets {

	const HANDLE = 'storeengine-freemius-connector-admin';

	public static function init(): void {
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	public static function enqueue( string $hook ): void {
		// Every StoreEngine admin screen: the admin app routes between pages on
		// the client, so the page has to be registered wherever the app loads.
		if ( ! defined( 'STOREENGINE_PLUGIN_SLUG' ) || false === strpos( $hook, '_page_' . STOREENGINE_PLUGIN_SLUG ) ) {
			return;
		}

		$dir   = SE_FREEMIUS_CONNECTOR_DIR . 'assets/build/';
		$url   = SE_FREEMIUS_CONNECTOR_URL . 'assets/build/';
		$asset = is_file( $dir . 'admin.asset.php' ) ? include $dir . 'admin.asset.php' : [];
		$asset = is_array( $asset ) ? $asset : [];

		if ( ! is_file( $dir . 'admin.js' ) ) {
			return;
		}

		if ( is_file( $dir . 'admin.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'admin.css', [], (string) filemtime( $dir . 'admin.css' ) );
		}

		wp_enqueue_script(
			self::HANDLE,
			$url . 'admin.js',
			array_merge( $asset['dependencies'] ?? [], [ 'storeengine-admin-scripts' ] ),
			$asset['version'] ?? SE_FREEMIUS_CONNECTOR_VERSION,
			true
		);
		wp_set_script_translations( self::HANDLE, 'storeengine-freemius-connector', SE_FREEMIUS_CONNECTOR_DIR . 'languages' );
	}
}
