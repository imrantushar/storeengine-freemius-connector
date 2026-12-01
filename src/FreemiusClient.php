<?php

namespace StoreEngineFreemiusConnector;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read client for the Freemius REST API (v1).
 *
 * Developer scope (default): requests go to
 * /v1/developers/{developer_id}/plugins/{id}/… and are signed the way
 * Freemius's own PHP SDK signs them:
 *
 *   Authorization: FS {developer_id}:{public_key}:{signature}
 *   signature      = base64url_nopad( hex( HMAC-SHA256( string_to_sign, secret ) ) )
 *   string_to_sign = METHOD \n content-md5 \n content-type \n Date \n path
 *
 * where path is the canonical "/v1/….json" path without the query string and
 * Date is RFC 2822. Fallback: a product API bearer token on
 * /v1/products/{id}/….
 *
 * Store keys are not used: Freemius only lets them list the store's products
 * (every /v1/stores/{id}/plugins/{id}/… path is "Invalid request path"), so
 * they cannot read customers, subscriptions, licenses or payments.
 */
final class FreemiusClient {

	const HOST      = 'https://api.freemius.com';
	const PAGE_SIZE = 50;

	private int $developer_id;
	private string $public_key;
	private string $secret_key;
	private string $token;
	/** Developer-scope collection name: the SDK uses "plugins", the API docs "products". */
	private string $noun;

	public function __construct( ?array $credentials = null ) {
		$s = $credentials ?? Settings::get();

		$this->developer_id = absint( $s['developer_id'] ?? 0 );
		$this->public_key   = (string) ( $s['public_key'] ?? '' );
		$this->secret_key   = (string) ( $s['secret_key'] ?? '' );
		$this->token        = (string) ( $s['api_token'] ?? '' );
		$this->noun         = 'products' === ( $s['path_noun'] ?? '' ) ? 'products' : 'plugins';
	}

	public function uses_keys(): bool {
		return $this->developer_id > 0 && '' !== $this->public_key && '' !== $this->secret_key;
	}

	public function set_noun( string $noun ): void {
		$this->noun = 'products' === $noun ? 'products' : 'plugins';
	}

	public function noun(): string {
		return $this->noun;
	}

	/**
	 * Canonical path for a product resource, e.g. ( 12, 'subscriptions.json' )
	 * → /v1/stores/9/plugins/12/subscriptions.json. Pass '' for the product itself.
	 */
	public function product_path( int $product_id, string $resource ): string {
		$resource = ltrim( $resource, '/' );
		$base     = $this->uses_keys()
			? '/v1/developers/' . $this->developer_id . '/' . $this->noun . '/' . $product_id
			: '/v1/products/' . $product_id;

		if ( '' === $resource || '.json' === $resource ) {
			return $base . '.json';
		}

		return $base . '/' . $resource;
	}

	/**
	 * Request signature, Freemius SDK algorithm (exposed for tests).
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
		if ( ! $this->uses_keys() && '' === $this->token ) {
			return new WP_Error( 'freemius_no_credentials', __( 'Add your Freemius developer ID, public key and secret key first.', 'storeengine-freemius-connector' ) );
		}

		$url = add_query_arg( $query, self::HOST . $path );

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$headers = [
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			];

			if ( $this->uses_keys() ) {
				$date                     = gmdate( 'D, d M Y H:i:s O' );
				$headers['Date']          = $date;
				$headers['Authorization'] = sprintf(
					'%s %d:%s:%s',
					$this->secret_key !== $this->public_key ? 'FS' : 'FSP',
					$this->developer_id,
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
	 * The developer's products (developer keys only). Tries the SDK's
	 * "plugins" path, then the docs' "products" path, and remembers which.
	 *
	 * @return array|WP_Error [{id, title, slug, secret_key?}]
	 */
	public function products_list() {
		if ( ! $this->uses_keys() ) {
			return new WP_Error( 'freemius_no_keys', __( 'Listing products needs the developer ID, public key and secret key.', 'storeengine-freemius-connector' ) );
		}

		$body = null;
		foreach ( [ $this->noun, 'plugins' === $this->noun ? 'products' : 'plugins' ] as $noun ) {
			$body = $this->request( '/v1/developers/' . $this->developer_id . '/' . $noun . '.json', [ 'count' => 100 ] );
			if ( ! is_wp_error( $body ) ) {
				$this->set_noun( $noun );
				break;
			}
			// Only a wrong path is worth retrying; auth errors are final.
			if ( 400 !== (int) ( $body->get_error_data()['status'] ?? 0 ) ) {
				break;
			}
		}
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$list = $body->plugins ?? $body->products ?? [];

		return array_map( static fn( $p ) => array_filter( [
			'id'         => (int) ( $p->id ?? 0 ),
			'title'      => (string) ( $p->title ?? $p->slug ?? '' ),
			'slug'       => (string) ( $p->slug ?? '' ),
			'type'       => (string) ( $p->type ?? '' ),
			'secret_key' => (string) ( $p->secret_key ?? '' ),
		], static fn( $v ) => '' !== $v ), is_array( $list ) ? $list : [] );
	}

	/**
	 * Store keys pasted into the developer fields are a common mix-up (the
	 * store settings page also shows an ID + public + secret key). If these
	 * keys work as store keys, return the developer ID(s) that own the
	 * store's products so the admin can be told exactly what to enter.
	 *
	 * @return int[]|null Developer IDs, or null when they aren't store keys.
	 */
	public function detect_store_keys(): ?array {
		if ( ! $this->uses_keys() ) {
			return null;
		}

		$path = '/v1/stores/' . $this->developer_id . '/plugins.json';
		$date = gmdate( 'D, d M Y H:i:s O' );
		$res  = wp_remote_get( self::HOST . $path . '?count=100', [
			'timeout' => 20,
			'headers' => [
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'Date'          => $date,
				'Authorization' => sprintf( 'FS %d:%s:%s', $this->developer_id, $this->public_key, self::signature( 'GET', $path, $date, $this->secret_key ) ),
			],
		] );

		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $res ) );
		$list = is_object( $body ) ? ( $body->plugins ?? $body->products ?? [] ) : [];

		return array_values( array_unique( array_filter( array_map( static fn( $p ) => (int) ( $p->developer_id ?? 0 ), is_array( $list ) ? $list : [] ) ) ) );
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
