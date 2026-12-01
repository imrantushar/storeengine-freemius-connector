<?php

namespace StoreEngineFreemiusConnector;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read client for the Freemius REST API (v1).
 *
 * Store scope (default): requests go to /v1/stores/{store_id}/plugins/{id}/…
 * and are signed the way Freemius's own PHP SDK signs them:
 *
 *   Authorization: FS {store_id}:{public_key}:{signature}
 *   signature      = base64url_nopad( hex( HMAC-SHA256( string_to_sign, secret ) ) )
 *   string_to_sign = METHOD \n content-md5 \n content-type \n Date \n path
 *
 * where path is the canonical "/v1/….json" path without the query string and
 * Date is RFC 2822. Fallback: a product API bearer token on
 * /v1/products/{id}/….
 */
final class FreemiusClient {

	const HOST      = 'https://api.freemius.com';
	const PAGE_SIZE = 50;

	private int $store_id;
	private string $public_key;
	private string $secret_key;
	private string $token;

	public function __construct( ?array $credentials = null ) {
		$s = $credentials ?? Settings::get();

		$this->store_id   = absint( $s['store_id'] ?? 0 );
		$this->public_key = (string) ( $s['public_key'] ?? '' );
		$this->secret_key = (string) ( $s['secret_key'] ?? '' );
		$this->token      = (string) ( $s['api_token'] ?? '' );
	}

	public function uses_store_scope(): bool {
		return $this->store_id > 0 && '' !== $this->public_key && '' !== $this->secret_key;
	}

	/**
	 * Canonical path for a product resource, e.g. ( 12, 'subscriptions.json' )
	 * → /v1/stores/9/plugins/12/subscriptions.json. Pass '' for the product itself.
	 */
	public function product_path( int $product_id, string $resource ): string {
		$resource = ltrim( $resource, '/' );
		$base     = $this->uses_store_scope()
			? '/v1/stores/' . $this->store_id . '/plugins/' . $product_id
			: '/v1/products/' . $product_id;

		if ( '' === $resource || '.json' === $resource ) {
			return $base . '.json';
		}

		return $base . '/' . $resource;
	}

	/**
	 * Signature for a store-scope request (exposed for tests).
	 */
	public static function signature( string $method, string $path, string $date, string $secret, string $content_md5 = '', string $content_type = 'application/json' ): string {
		$string_to_sign = implode( "\n", [ strtoupper( $method ), $content_md5, $content_type, $date, $path ] );

		return str_replace( '=', '', strtr( base64_encode( hash_hmac( 'sha256', $string_to_sign, $secret ) ), '+/', '-_' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * GET a canonical path ("/v1/….json").
	 *
	 * @return object|WP_Error
	 */
	public function request( string $path, array $query = [] ) {
		if ( ! $this->uses_store_scope() && '' === $this->token ) {
			return new WP_Error( 'freemius_no_credentials', __( 'Add your Freemius store ID, public key and secret key first.', 'storeengine-freemius-connector' ) );
		}

		$url = add_query_arg( $query, self::HOST . $path );

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$headers = [
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			];

			if ( $this->uses_store_scope() ) {
				$date                     = gmdate( 'D, d M Y H:i:s O' );
				$headers['Date']          = $date;
				$headers['Authorization'] = sprintf(
					'%s %d:%s:%s',
					$this->secret_key !== $this->public_key ? 'FS' : 'FSP',
					$this->store_id,
					$this->public_key,
					self::signature( 'GET', $path, $date, $this->secret_key )
				);
			} else {
				$headers['Authorization'] = 'Bearer ' . $this->token;
			}

			$response = wp_remote_get( $url, [
				'timeout' => 30,
				'headers' => $headers,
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
	 * GET a product-scoped resource, e.g. get( 123, 'subscriptions/9.json' ).
	 *
	 * @return object|WP_Error
	 */
	public function get( int $product_id, string $resource, array $query = [] ) {
		return $this->request( $this->product_path( $product_id, $resource ), $query );
	}

	/**
	 * Products in the store (store scope only).
	 *
	 * @return array|WP_Error [{id, title, slug, secret_key?}]
	 */
	public function store_products() {
		if ( ! $this->uses_store_scope() ) {
			return new WP_Error( 'freemius_no_store', __( 'Listing products needs the store ID, public key and secret key.', 'storeengine-freemius-connector' ) );
		}

		$body = $this->request( '/v1/stores/' . $this->store_id . '/plugins.json', [ 'count' => 100 ] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$list = $body->plugins ?? $body->products ?? [];

		return array_map( static fn( $p ) => array_filter( [
			'id'         => (int) ( $p->id ?? 0 ),
			'title'      => (string) ( $p->title ?? $p->slug ?? '' ),
			'slug'       => (string) ( $p->slug ?? '' ),
			'secret_key' => (string) ( $p->secret_key ?? '' ),
		], static fn( $v ) => '' !== $v ), is_array( $list ) ? $list : [] );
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
		return $this->get( $product_id, '' );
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
