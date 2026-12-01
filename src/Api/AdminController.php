<?php

namespace StoreEngineFreemiusConnector\Api;

use StoreEngine\Utils\Helper;
use StoreEngineFreemiusConnector\Applier;
use StoreEngineFreemiusConnector\Campaigns;
use StoreEngineFreemiusConnector\Fetcher;
use StoreEngineFreemiusConnector\Importer;
use StoreEngineFreemiusConnector\Jobs;
use StoreEngineFreemiusConnector\Payments;
use StoreEngineFreemiusConnector\Reviewer;
use StoreEngineFreemiusConnector\AffiliateImport;
use StoreEngineFreemiusConnector\FreemiusClient;
use StoreEngineFreemiusConnector\Mapper;
use StoreEngineFreemiusConnector\Reconciler;
use StoreEngineFreemiusConnector\Records;
use StoreEngineFreemiusConnector\Settings;
use StoreEngineFreemiusConnector\Connector;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin REST API for the Freemius Connector page.
 * Base: /wp-json/storeengine-freemius-connector/v1/…
 */
final class AdminController {

	const NS   = 'storeengine-freemius-connector/v1';
	const BASE = '';

	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		Campaigns::init();
	}

	public static function permission(): bool {
		return current_user_can( 'manage_storeengine_settings' );
	}

	private static function route( string $path, string $methods, callable $callback ): void {
		register_rest_route( self::NS, self::BASE . $path, [
			'methods'             => $methods,
			'callback'            => $callback,
			'permission_callback' => [ __CLASS__, 'permission' ],
		] );
	}

	public static function register_routes(): void {
		self::route( '/settings', WP_REST_Server::READABLE, [ __CLASS__, 'get_settings' ] );
		self::route( '/settings', WP_REST_Server::CREATABLE, [ __CLASS__, 'save_settings' ] );
		self::route( '/test', WP_REST_Server::CREATABLE, [ __CLASS__, 'test_connection' ] );
		self::route( '/status', WP_REST_Server::READABLE, [ __CLASS__, 'status' ] );
		self::route( '/tick', WP_REST_Server::CREATABLE, [ __CLASS__, 'tick' ] );
		self::route( '/addons/activate', WP_REST_Server::CREATABLE, [ __CLASS__, 'activate_addons' ] );

		self::route( '/fetch', WP_REST_Server::CREATABLE, [ __CLASS__, 'start_fetch' ] );
		self::route( '/fetch/cancel', WP_REST_Server::CREATABLE, [ __CLASS__, 'cancel_fetch' ] );

		self::route( '/map', WP_REST_Server::READABLE, [ __CLASS__, 'get_map' ] );
		self::route( '/map', WP_REST_Server::CREATABLE, [ __CLASS__, 'save_map' ] );
		self::route( '/map/suggest', WP_REST_Server::READABLE, [ __CLASS__, 'suggest_map' ] );
		self::route( '/products', WP_REST_Server::READABLE, [ __CLASS__, 'search_products' ] );
		self::route( '/products/(?P<id>\d+)/prices', WP_REST_Server::READABLE, [ __CLASS__, 'product_prices' ] );

		self::route( '/review', WP_REST_Server::CREATABLE, [ __CLASS__, 'start_review' ] );
		self::route( '/review/items', WP_REST_Server::READABLE, [ __CLASS__, 'review_items' ] );
		self::route( '/import', WP_REST_Server::CREATABLE, [ __CLASS__, 'start_import' ] );
		self::route( '/import/cancel', WP_REST_Server::CREATABLE, [ __CLASS__, 'cancel_import' ] );

		self::route( '/affiliates/upload', WP_REST_Server::CREATABLE, [ __CLASS__, 'affiliates_upload' ] );
		self::route( '/affiliates/import', WP_REST_Server::CREATABLE, [ __CLASS__, 'affiliates_import' ] );

		self::route( '/records', WP_REST_Server::READABLE, [ __CLASS__, 'get_records' ] );
		self::route( '/records/apply', WP_REST_Server::CREATABLE, [ __CLASS__, 'apply_records' ] );
		self::route( '/records/gemcrm', WP_REST_Server::CREATABLE, [ __CLASS__, 'push_gemcrm' ] );
		self::route( '/records/(?P<id>\d+)/apply', WP_REST_Server::CREATABLE, [ __CLASS__, 'apply_one' ] );
		self::route( '/records/(?P<id>\d+)/sync', WP_REST_Server::CREATABLE, [ __CLASS__, 'sync_one' ] );
	}

	/* ---------------- Settings / status ---------------- */

	public static function get_settings() {
		return rest_ensure_response( Settings::to_public() );
	}

	public static function save_settings( WP_REST_Request $request ) {
		return rest_ensure_response( Settings::update( (array) $request->get_json_params() ) );
	}

	/**
	 * Developer keys: list the developer's products (remembered for the
	 * product picker, together with the path style that worked). Then check
	 * each selected product is readable.
	 */
	public static function test_connection() {
		if ( Settings::has_legacy_store_keys() && ! Settings::has_credentials() ) {
			return new WP_Error( 'freemius_store_keys', __( 'Freemius store keys can only list products, not read customers, subscriptions or payments. Enter your developer ID, public key and secret key (Freemius → My Profile → Keys).', 'storeengine-freemius-connector' ), [ 'status' => 400 ] );
		}
		if ( ! Settings::has_credentials() ) {
			return new WP_Error( 'freemius_not_connected', __( 'Add your Freemius developer ID, public key and secret key first.', 'storeengine-freemius-connector' ), [ 'status' => 400 ] );
		}

		$client   = new FreemiusClient();
		$products = [];

		if ( $client->uses_keys() ) {
			$list = $client->products_list();
			if ( is_wp_error( $list ) ) {
				$status = (int) ( $list->get_error_data()['status'] ?? 0 );

				$developers = $client->detect_store_keys();
				if ( null !== $developers ) {
					$developer_id = $developers[0] ?? 0;

					return new WP_Error( 'freemius_store_keys', $developer_id
						? sprintf(
							/* translators: 1: store id, 2: developer id. */
							__( 'These are your store keys (store %1$d). Freemius only lets store keys list products, not read customers or payments. Enter your developer keys from Freemius → My Profile → Keys — your developer ID is %2$d.', 'storeengine-freemius-connector' ),
							(int) Settings::get_value( 'developer_id' ),
							$developer_id
						)
						: sprintf(
							/* translators: %d: store id. */
							__( 'These are your store keys (store %d). Freemius only lets store keys list products. Enter your developer keys from Freemius → My Profile → Keys.', 'storeengine-freemius-connector' ),
							(int) Settings::get_value( 'developer_id' )
						), [
							'status'       => 400,
							'developer_id' => $developer_id,
						] );
				}

				return new WP_Error( $list->get_error_code(), 401 === $status
					? __( 'Freemius did not accept these keys. Use the developer ID, public key and secret key from Freemius → My Profile → Keys (store keys cannot read customer data).', 'storeengine-freemius-connector' )
					: sprintf(
						/* translators: %s: error. */
						__( 'Could not read your Freemius products: %s', 'storeengine-freemius-connector' ),
						$list->get_error_message()
					), [ 'status' => 400 ] );
			}
			Settings::set_products( $list );
			Settings::set_value( 'path_noun', $client->noun() );
			$products = array_map( static fn( $p ) => [ 'id' => $p['id'], 'title' => $p['title'] ?? '' ], $list );
		}

		$checked = [];
		foreach ( Settings::product_ids() as $id ) {
			$product = $client->product( $id );
			if ( is_wp_error( $product ) ) {
				return new WP_Error( $product->get_error_code(), sprintf(
					/* translators: 1: Freemius product id, 2: error. */
					__( 'Product %1$d: %2$s', 'storeengine-freemius-connector' ),
					$id,
					$product->get_error_message()
				), [ 'status' => 400 ] );
			}
			$checked[] = [
				'id'    => $id,
				'title' => (string) ( $product->title ?? $product->slug ?? $id ),
			];
		}

		return rest_ensure_response( [
			'ok'       => true,
			'scope'    => $client->uses_keys() ? 'developer' : 'product',
			'products' => $products,
			'checked'  => $checked,
			'ready'    => ! empty( $checked ),
			'settings' => Settings::to_public(),
		] );
	}

	/**
	 * Run one chunk of the job in progress, then report status. The admin
	 * page calls this while it is open, so progress never depends on the
	 * site's WP-Cron / loopback requests.
	 */
	public static function tick() {
		$ran = Jobs::tick();
		$res = self::status();
		$res->data['ticked'] = $ran;

		return $res;
	}

	public static function activate_addons() {
		$result = Connector::activate_addons();
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 400 ] );
		}

		return rest_ensure_response( [
			'activated'      => $result,
			'missing_addons' => Connector::missing_addons(),
		] );
	}

	public static function status() {
		return rest_ensure_response( [
			'review'           => Reviewer::state(),
			'summary'          => Reviewer::summary(),
			'import'           => Importer::state(),
			'affiliates'       => AffiliateImport::available(),
			'fetch'            => Fetcher::state(),
			'apply'            => Applier::public_state(),
			'counts'           => Records::status_counts( [] ),
			'unmapped'         => Records::query( [ 'mapped' => 'no', 'status' => array_diff( Records::STATUSES, [ 'replaced' ] ) ], 1, 1 )['total'],
			'connected'        => Settings::is_connected(),
			'dependencies_met' => Connector::dependencies_met(),
			'missing_addons'   => Connector::missing_addons(),
			'pro_active'       => Connector::pro_active(),
			'plugins_url'      => admin_url( 'plugins.php' ),
			'gemcrm'           => Campaigns::gemcrm_available(),
		] );
	}

	/* ---------------- Fetch ---------------- */

	public static function start_fetch() {
		$state = Fetcher::start();
		if ( ! empty( $state['error'] ) && empty( $state['running'] ) && empty( $state['started_at'] ) ) {
			return new WP_Error( 'freemius_fetch', $state['error'], [ 'status' => 400 ] );
		}

		return rest_ensure_response( $state );
	}

	public static function cancel_fetch() {
		Fetcher::cancel();

		return rest_ensure_response( Fetcher::state() );
	}

	/* ---------------- Review & import ---------------- */

	public static function start_review() {
		if ( Fetcher::state()['running'] ) {
			return new WP_Error( 'freemius_fetch_running', __( 'Wait for the fetch to finish.', 'storeengine-freemius-connector' ), [ 'status' => 409 ] );
		}

		return rest_ensure_response( Reviewer::start() );
	}

	/** Drill-down list behind a review count. */
	public static function review_items( WP_REST_Request $request ) {
		$kind     = sanitize_key( (string) $request->get_param( 'kind' ) );
		$review   = sanitize_key( (string) $request->get_param( 'review' ) );
		$page     = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page = min( 100, max( 5, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );

		switch ( $kind ) {
			case 'customers':
				return rest_ensure_response( Reviewer::users( $review, $page, $per_page ) );
			case 'payments':
			case 'refunds':
				return rest_ensure_response( Payments::query( [
					'type'   => 'refunds' === $kind ? 'refund' : 'payment',
					'review' => $review,
				], $page, $per_page ) );
			default:
				return rest_ensure_response( Records::query( [ 'review' => $review ], $page, $per_page ) );
		}
	}

	public static function start_import( WP_REST_Request $request ) {
		if ( ! Connector::dependencies_met() ) {
			return new WP_Error( 'freemius_dependencies', __( 'Importing needs StoreEngine Pro with the Subscription and License Management addons turned on.', 'storeengine-freemius-connector' ), [ 'status' => 400 ] );
		}

		$body   = (array) $request->get_json_params();
		$result = Importer::start( [
			'customers' => ! empty( $body['customers'] ),
			'purchases' => ! empty( $body['purchases'] ),
			'link'      => ! empty( $body['link'] ),
			'payments'  => ! empty( $body['payments'] ),
		] );

		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 400 ] );
		}

		return rest_ensure_response( $result );
	}

	public static function cancel_import() {
		Importer::cancel();

		return rest_ensure_response( Importer::state() );
	}

	/* ---------------- Affiliates (Freemius CSV export) ---------------- */

	public static function affiliates_upload( WP_REST_Request $request ) {
		$result = AffiliateImport::upload( $request->get_file_params()['file'] ?? null );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 400 ] );
		}

		return rest_ensure_response( $result );
	}

	public static function affiliates_import( WP_REST_Request $request ) {
		$body   = (array) $request->get_json_params();
		$result = AffiliateImport::import_chunk( sanitize_text_field( (string) ( $body['token'] ?? '' ) ), absint( $body['chunk'] ?? 0 ) );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 400 ] );
		}

		return rest_ensure_response( $result );
	}

	/* ---------------- Map ---------------- */

	public static function get_map() {
		return rest_ensure_response( Mapper::rows() );
	}

	public static function save_map( WP_REST_Request $request ) {
		$items = (array) ( $request->get_json_params()['items'] ?? [] );

		return rest_ensure_response( [
			'saved' => Mapper::save( $items ),
			'rows'  => Mapper::rows(),
		] );
	}

	public static function suggest_map( WP_REST_Request $request ) {
		$product_id = absint( $request->get_param( 'product_id' ) );
		$plan_id    = absint( $request->get_param( 'fs_plan_id' ) );

		return rest_ensure_response( Mapper::suggest( $product_id, $plan_id ? $plan_id : null ) );
	}

	public static function search_products( WP_REST_Request $request ) {
		$query = new \WP_Query( [
			'post_type'      => Helper::PRODUCT_POST_TYPE,
			'post_status'    => [ 'publish', 'private', 'draft' ],
			's'              => sanitize_text_field( (string) $request->get_param( 'search' ) ),
			'posts_per_page' => 30,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		] );

		$include = absint( $request->get_param( 'include' ) );
		$posts   = $query->posts;
		if ( $include && ! in_array( $include, wp_list_pluck( $posts, 'ID' ), true ) ) {
			$extra = get_post( $include );
			if ( $extra && Helper::PRODUCT_POST_TYPE === $extra->post_type ) {
				$posts[] = $extra;
			}
		}

		return rest_ensure_response( array_map( static fn( $p ) => [
			'value' => (int) $p->ID,
			'label' => $p->post_title ? $p->post_title : '#' . $p->ID,
		], $posts ) );
	}

	public static function product_prices( WP_REST_Request $request ) {
		return rest_ensure_response( Mapper::product_prices( absint( $request['id'] ) ) );
	}

	/* ---------------- Records ---------------- */

	public static function get_records( WP_REST_Request $request ) {
		$params   = $request->get_query_params();
		$filters  = Campaigns::filters_from( $params );
		$page     = max( 1, absint( $params['page'] ?? 1 ) );
		$per_page = min( 100, max( 5, absint( $params['per_page'] ?? 20 ) ) );
		$result   = Records::query( $filters, $page, $per_page );

		return rest_ensure_response( array_merge( $result, [
			'counts'     => Records::status_counts( $filters ),
			'plans'      => Records::plan_options(),
			'export_url' => Campaigns::export_url( array_filter( [
				'status'        => implode( ',', $filters['status'] ),
				'fs_plan_id'    => $filters['fs_plan_id'],
				'billing_cycle' => $filters['billing_cycle'],
				'billing'       => $filters['billing'],
				'apply_state'   => $filters['apply_state'],
				'mapped'        => $filters['mapped'],
				'key_reissued'  => $filters['key_reissued'],
				'search'        => $filters['search'],
			], static fn( $v ) => '' !== $v && 0 !== $v && null !== $v ) ),
		] ) );
	}

	/** Bulk actions take either explicit `ids` or the current `filters`. */
	private static function target_ids( WP_REST_Request $request ): array {
		$body = (array) $request->get_json_params();
		if ( ! empty( $body['ids'] ) ) {
			return array_map( 'absint', (array) $body['ids'] );
		}

		return Records::ids( Campaigns::filters_from( (array) ( $body['filters'] ?? [] ) ) );
	}

	public static function apply_records( WP_REST_Request $request ) {
		if ( ! Connector::dependencies_met() ) {
			return new WP_Error( 'freemius_dependencies', __( 'Turn on the Subscription and License Management addons first.', 'storeengine-freemius-connector' ), [ 'status' => 400 ] );
		}
		if ( Applier::state()['running'] ) {
			return new WP_Error( 'freemius_apply_running', __( 'An apply run is already in progress.', 'storeengine-freemius-connector' ), [ 'status' => 409 ] );
		}

		return rest_ensure_response( Applier::start( self::target_ids( $request ) ) );
	}

	public static function apply_one( WP_REST_Request $request ) {
		if ( ! Connector::dependencies_met() ) {
			return new WP_Error( 'freemius_dependencies', __( 'Turn on the Subscription and License Management addons first.', 'storeengine-freemius-connector' ), [ 'status' => 400 ] );
		}

		$result = Applier::apply( absint( $request['id'] ) );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 400 ] );
		}

		$record = Records::get( absint( $request['id'] ) );

		return rest_ensure_response( [ 'result' => $result, 'record' => $record ? Records::to_public( $record ) : null ] );
	}

	public static function sync_one( WP_REST_Request $request ) {
		$result = Reconciler::sync_record( absint( $request['id'] ) );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 400 ] );
		}

		$record = Records::get( absint( $request['id'] ) );

		return rest_ensure_response( [ 'record' => $record ? Records::to_public( $record ) : null ] );
	}

	public static function push_gemcrm( WP_REST_Request $request ) {
		$ids = array_slice( self::target_ids( $request ), 0, 2000 );

		return rest_ensure_response( Campaigns::push_to_gemcrm( $ids ) );
	}
}
