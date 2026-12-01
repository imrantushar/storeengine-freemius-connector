<?php

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connection settings. The API token and webhook secret are never sent back
 * to the browser — reads return whether they are set plus a masked tail.
 */
final class Settings {

	const OPTION = 'storeengine_freemius_connector';

	const DEFAULTS = [
		'product_ids'   => [],
		'api_token'     => '',
		'secret_key'    => '',
		'portal_url'    => 'https://users.freemius.com/',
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

	public static function is_connected(): bool {
		return '' !== (string) self::get_value( 'api_token' ) && ! empty( self::product_ids() );
	}

	public static function to_public(): array {
		$s = self::get();

		return [
			'product_ids'     => self::product_ids(),
			'portal_url'      => (string) $s['portal_url'],
			'apply_statuses'  => array_values( (array) $s['apply_statuses'] ),
			'has_api_token'   => '' !== (string) $s['api_token'],
			'api_token_hint'  => self::mask( (string) $s['api_token'] ),
			'has_secret_key'  => '' !== (string) $s['secret_key'],
			'secret_key_hint' => self::mask( (string) $s['secret_key'] ),
			'webhook_url'     => rest_url( Api\AdminController::NS . '/webhook' ),
		];
	}

	/**
	 * Save from the admin form. Empty token/secret fields keep the stored
	 * value, so the masked form can be re-submitted safely.
	 */
	public static function update( array $input ): array {
		$s = self::get();

		if ( array_key_exists( 'product_ids', $input ) ) {
			$ids = is_array( $input['product_ids'] ) ? $input['product_ids'] : preg_split( '/[\s,]+/', (string) $input['product_ids'] );
			$s['product_ids'] = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		}

		foreach ( [ 'api_token', 'secret_key' ] as $key ) {
			if ( isset( $input[ $key ] ) && '' !== trim( (string) $input[ $key ] ) ) {
				$s[ $key ] = trim( sanitize_text_field( (string) $input[ $key ] ) );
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

	private static function mask( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		return str_repeat( '•', 8 ) . substr( $value, -4 );
	}
}
