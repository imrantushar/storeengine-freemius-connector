<?php
/**
 * Admin app for the connector's own top-level page.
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
		if ( 'toplevel_page_' . Connector::PAGE_SLUG !== $hook ) {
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
			wp_enqueue_style( self::HANDLE, $url . 'admin.css', [ 'wp-components' ], (string) filemtime( $dir . 'admin.css' ) );
		}

		wp_enqueue_script( self::HANDLE, $url . 'admin.js', $asset['dependencies'] ?? [], $asset['version'] ?? SE_FREEMIUS_CONNECTOR_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'storeengine-freemius-connector', SE_FREEMIUS_CONNECTOR_DIR . 'languages' );

		wp_localize_script( self::HANDLE, 'sefcData', [
			'pageUrl'         => Connector::page_url(),
			'subscriptionUrl' => admin_url( 'admin.php?page=storeengine-subscriptions&action=edit&id=' ),
			'orderUrl'        => admin_url( 'admin.php?page=storeengine-orders&action=edit&id=' ),
			'licensesUrl'     => admin_url( 'admin.php?page=storeengine-manage-licenses' ),
			'version'         => SE_FREEMIUS_CONNECTOR_VERSION,
		] );
	}
}
