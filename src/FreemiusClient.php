<?php

namespace StoreEngineFreemiusConnector;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin read client for the Freemius REST API (v1), authenticated with the
 * product's API bearer token (Freemius dashboard → Settings → API Token).
 */
final class FreemiusClient {

	const BASE      = 'https://api.freemius.com/v1/';
	const PAGE_SIZE = 50;

	private string $token;

	public function __construct( ?string $token = null ) {
		$this->token = (string) ( $token ?? Settings::get_value( 'api_token' ) );
	}

	/**
	 * GET a product-scoped path, e.g. get( 123, 'subscriptions/9.json' ).
	 *
	 * @return object|WP_Error
	 */
	public function get( int $product_id, string $path, array $query = [] ) {
		if ( '' === $this->token ) {
			return new WP_Error( 'freemius_no_token', __( 'Freemius API token is not set.', 'storeengine-freemius-connector' ) );
		}

		$url = add_query_arg( $query, self::BASE . 'products/' . $product_id . '/' . ltrim( $path, '/' ) );

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$response = wp_remote_get( $url, [
				'timeout' => 30,
				'headers' => [
					'Authorization' => 'Bearer ' . $this->token,
					'Accept'        => 'application/json',
				],
			] );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			// Rate limited: back off briefly and retry.
			if ( 429 === $code ) {
				sleep( 2 * ( $attempt + 1 ) );
				continue;
			}

			$body = json_decode( wp_remote_retrieve_body( $response ) );

			if ( $code >= 400 ) {
				$message = is_object( $body ) && isset( $body->error->message ) ? (string) $body->error->message : sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Freemius API returned HTTP %d.', 'storeengine-freemius-connector' ),
					$code
				);

				return new WP_Error( 'freemius_http_' . $code, $message, [ 'status' => $code ] );
			}

			if ( ! is_object( $body ) ) {
				return new WP_Error( 'freemius_bad_json', __( 'Freemius API returned an unreadable response.', 'storeengine-freemius-connector' ) );
			}

			return $body;
		}

		return new WP_Error( 'freemius_rate_limited', __( 'Freemius API rate limit reached. Try again shortly.', 'storeengine-freemius-connector' ) );
	}

	/**
	 * One page of a list endpoint.
	 *
	 * @return array|WP_Error List items.
	 */
	public function page( int $product_id, string $resource, int $offset, array $query = [] ) {
		$body = $this->get( $product_id, $resource . '.json', array_merge( $query, [
			'count'  => self::PAGE_SIZE,
			'offset' => $offset,
		] ) );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$key = basename( $resource );

		return isset( $body->{$key} ) && is_array( $body->{$key} ) ? $body->{$key} : [];
	}

	/** @return object|WP_Error */
	public function product( int $product_id ) {
		return $this->get( $product_id, '.json' );
	}

	/** @return object|WP_Error */
	public function subscription( int $product_id, int $id ) {
		return $this->get( $product_id, "subscriptions/{$id}.json", [ 'extended' => 'true' ] );
	}

	/** @return object|WP_Error */
	public function license( int $product_id, int $id ) {
		return $this->get( $product_id, "licenses/{$id}.json" );
	}

	/** @return object|WP_Error */
	public function user( int $product_id, int $id ) {
		return $this->get( $product_id, "users/{$id}.json" );
	}

	/** @return array|WP_Error */
	public function subscription_payments( int $product_id, int $subscription_id ) {
		$body = $this->get( $product_id, "subscriptions/{$subscription_id}/payments.json", [ 'count' => self::PAGE_SIZE ] );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return isset( $body->payments ) && is_array( $body->payments ) ? $body->payments : [];
	}
}
