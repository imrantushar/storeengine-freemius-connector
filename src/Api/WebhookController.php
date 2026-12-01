<?php

namespace StoreEngineFreemiusConnector\Api;

use StoreEngineFreemiusConnector\Reconciler;
use StoreEngineFreemiusConnector\Settings;
use StoreEngineFreemiusConnector\Connector;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Freemius webhook receiver.
 *
 * Freemius signs the raw body with the product secret key
 * (`x-signature: hash_hmac( 'sha256', body, secret )`); see
 * Settings::webhook_secrets() for the keys accepted. After verifying, we
 * only read the subscription / license ids from the event and re-fetch those
 * objects from the Freemius API before changing anything — the payload is
 * never trusted as data.
 */
final class WebhookController {

	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	public static function register_routes(): void {
		register_rest_route( AdminController::NS, AdminController::BASE . '/webhook', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ __CLASS__, 'handle' ],
			'permission_callback' => '__return_true', // Authenticated by the HMAC signature below.
		] );
	}

	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$body  = (string) $request->get_body();
		$sig   = (string) $request->get_header( 'x-signature' );
		$valid = false;

		// Freemius signs with the product's secret key; store/explicit secrets are accepted too.
		foreach ( Settings::webhook_secrets() as $secret ) {
			if ( '' !== $sig && hash_equals( hash_hmac( 'sha256', $body, $secret ), $sig ) ) {
				$valid = true;
				break;
			}
		}

		if ( ! $valid ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'invalid_signature' ], 401 );
		}

		$event = json_decode( $body );
		if ( ! is_object( $event ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'bad_json' ], 400 );
		}

		$product_id = absint( $event->plugin_id ?? $event->product_id ?? 0 );
		if ( ! $product_id || ! in_array( $product_id, Settings::product_ids(), true ) ) {
			// Not one of ours — acknowledge so Freemius stops retrying.
			return new WP_REST_Response( [ 'ok' => true, 'ignored' => 'product' ], 200 );
		}

		if ( ! Connector::dependencies_met() ) {
			return new WP_REST_Response( [ 'ok' => true, 'ignored' => 'dependencies' ], 200 );
		}

		$objects         = $event->objects ?? new \stdClass();
		$subscription_id = absint( $objects->subscription->id ?? $objects->payment->subscription_id ?? $event->data->subscription_id ?? 0 );
		$license_id      = absint( $objects->license->id ?? $objects->payment->license_id ?? $objects->subscription->license_id ?? $event->data->license_id ?? 0 );

		if ( ! $subscription_id && ! $license_id ) {
			return new WP_REST_Response( [ 'ok' => true, 'ignored' => 'no_ids', 'type' => (string) ( $event->type ?? '' ) ], 200 );
		}

		$result = Reconciler::sync_from_ids( $product_id, $subscription_id, $license_id );

		if ( is_wp_error( $result ) ) {
			// 500 makes Freemius retry; the daily sync is the backstop either way.
			return new WP_REST_Response( [ 'ok' => false, 'error' => $result->get_error_code() ], 500 );
		}

		do_action( 'storeengine_freemius_connector/webhook_processed', (string) ( $event->type ?? '' ), $subscription_id, $license_id );

		return new WP_REST_Response( [ 'ok' => true, 'type' => (string) ( $event->type ?? '' ) ], 200 );
	}
}
