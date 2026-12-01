<?php

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connection settings.
 *
 * Primary auth is the Freemius **developer** scope: developer ID + public key
 * + secret key (Freemius dashboard → My Profile → Keys). One set of keys reads
 * every product; the products to migrate are picked from the developer's
 * product list. A product API bearer token can still be used as a fallback.
 *
 * Store keys are not enough: Freemius only lets them list products, not read
 * customers, subscriptions, licenses or payments.
 *
 * Secrets are never sent back to the browser — reads return whether they are
 * set plus a masked tail.
 */
final class Settings {

	const OPTION = 'storeengine_freemius_connector';

	const SECRETS = [ 'secret_key', 'api_token', 'webhook_secret' ];

	const DEFAULTS = [
		'developer_id'   => 0,
		// Developer-scope collection name that worked ("plugins" or "products").
		'path_noun'      => 'plugins',
		'public_key'     => '',
		'secret_key'     => '',
		'product_ids'    => [],
		// Store's products as last listed by "Test connection": [{id, title, slug, secret_key?}].
		'products'       => [],
		'api_token'      => '',
		'webhook_secret' => '',
		'portal_url'     => 'https://users.freemius.com/',
		'apply_statuses' => [ 'active', 'trial', 'past_due', 'cancelled', 'expired', 'lifetime', 'non_renewing' ],
	];

	public static function get(): array {
		$saved = get_option( self::OPTION, [] );

		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : [] );
	}

	public static function get_value( string $key ) {
		return self::get()[ $key ] ?? null;
	}

	/** @return int[] */
	public static function product_ids(): array {
		return array_values( array_filter( array_map( 'absint', (array) self::get_value( 'product_ids' ) ) ) );
	}

	public static function has_keys(): bool {
		$s = self::get();

		return absint( $s['developer_id'] ) > 0 && '' !== (string) $s['public_key'] && '' !== (string) $s['secret_key'];
	}

	public static function has_credentials(): bool {
		return self::has_keys() || '' !== (string) self::get_value( 'api_token' );
	}

	/** Keys saved by v1.1.0's store-key form, which cannot read data. */
	public static function has_legacy_store_keys(): bool {
		$s = self::get();

		return ! empty( $s['store_id'] ) && empty( $s['developer_id'] );
	}

	public static function is_connected(): bool {
		return self::has_credentials() && ! empty( self::product_ids() );
	}

	/**
	 * Secrets a webhook may be signed with. Freemius signs webhooks with the
	 * product's secret key; we also accept the store secret and an explicit
	 * webhook secret.
	 *
	 * @return string[]
	 */
	public static function webhook_secrets(): array {
		$s       = self::get();
		$secrets = [ (string) $s['webhook_secret'], (string) $s['secret_key'] ];
		foreach ( (array) $s['products'] as $product ) {
			$secrets[] = (string) ( $product['secret_key'] ?? '' );
		}

		return array_values( array_unique( array_filter( $secrets ) ) );
	}

	public static function to_public(): array {
		$s      = self::get();
		$legacy = self::has_legacy_store_keys();
		// v1.1.0 store keys can't read data: don't present them as this account's keys.
		if ( $legacy ) {
			$s['public_key'] = '';
			$s['secret_key'] = '';
		}

		return [
			'developer_id'        => absint( $s['developer_id'] ) ? absint( $s['developer_id'] ) : '',
			'legacy_store_keys'   => $legacy,
			'public_key'          => (string) $s['public_key'],
			'has_secret_key'      => '' !== (string) $s['secret_key'],
			'secret_key_hint'     => self::mask( (string) $s['secret_key'] ),
			'product_ids'         => self::product_ids(),
			'products'            => array_map( static fn( $p ) => [
				'id'    => (int) ( $p['id'] ?? 0 ),
				'title' => (string) ( $p['title'] ?? '' ),
				'slug'  => (string) ( $p['slug'] ?? '' ),
			], (array) $s['products'] ),
			'has_api_token'       => '' !== (string) $s['api_token'],
			'api_token_hint'      => self::mask( (string) $s['api_token'] ),
			'has_webhook_secret'  => '' !== (string) $s['webhook_secret'],
			'webhook_secret_hint' => self::mask( (string) $s['webhook_secret'] ),
			'portal_url'          => (string) $s['portal_url'],
			'apply_statuses'      => array_values( (array) $s['apply_statuses'] ),
			'webhook_url'         => rest_url( Api\AdminController::NS . '/webhook' ),
		];
	}

	/**
	 * Save from the admin form. Empty secret fields keep the stored value, so
	 * the masked form can be re-submitted safely.
	 */
	public static function update( array $input ): array {
		$s = self::get();

		if ( array_key_exists( 'developer_id', $input ) ) {
			$new_id     = absint( $input['developer_id'] );
			$new_secret = ! empty( $input['secret_key'] ) && '' !== trim( (string) $input['secret_key'] );
			$changed    = $new_id !== absint( $s['developer_id'] );
			// A secret saved for another account (or v1.1.0 store keys) is no use here.
			if ( $new_id && ( $changed || ! empty( $s['store_id'] ) ) && ! $new_secret ) {
				$s['secret_key'] = '';
			}
			$s['developer_id'] = $new_id;
			if ( $new_id ) {
				unset( $s['store_id'] );
			}
		}

		if ( array_key_exists( 'public_key', $input ) ) {
			$s['public_key'] = trim( sanitize_text_field( (string) $input['public_key'] ) );
		}

		if ( array_key_exists( 'product_ids', $input ) ) {
			$ids              = is_array( $input['product_ids'] ) ? $input['product_ids'] : preg_split( '/[\s,]+/', (string) $input['product_ids'] );
			$s['product_ids'] = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		}

		foreach ( self::SECRETS as $key ) {
			if ( isset( $input[ $key ] ) && '' !== trim( (string) $input[ $key ] ) ) {
				$s[ $key ] = trim( sanitize_text_field( (string) $input[ $key ] ) );
			}
		}
		// Explicit removal of the optional fallbacks.
		foreach ( [ 'api_token', 'webhook_secret' ] as $key ) {
			if ( ! empty( $input[ 'clear_' . $key ] ) ) {
				$s[ $key ] = '';
			}
		}

		if ( isset( $input['portal_url'] ) ) {
			$s['portal_url'] = esc_url_raw( (string) $input['portal_url'] );
		}

		if ( isset( $input['apply_statuses'] ) && is_array( $input['apply_statuses'] ) ) {
			$s['apply_statuses'] = array_values( array_intersect( array_map( 'sanitize_key', $input['apply_statuses'] ), Records::STATUSES ) );
		}

		update_option( self::OPTION, $s, false );

		return self::to_public();
	}

	public static function set_value( string $key, $value ): void {
		$s         = self::get();
		$s[ $key ] = $value;
		update_option( self::OPTION, $s, false );
	}

	/** @return int[] Freemius products of type "bundle". */
	public static function bundle_product_ids(): array {
		$ids = [];
		foreach ( (array) self::get_value( 'products' ) as $product ) {
			if ( 'bundle' === ( $product['type'] ?? '' ) ) {
				$ids[] = (int) $product['id'];
			}
		}

		return $ids;
	}

	/** Remember the developer's products (incl. their secret keys when Freemius returns them). */
	public static function set_products( array $products ): void {
		$s             = self::get();
		$s['products'] = array_values( $products );
		update_option( self::OPTION, $s, false );
	}

	private static function mask( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		return str_repeat( '•', 8 ) . substr( $value, -4 );
	}
}
