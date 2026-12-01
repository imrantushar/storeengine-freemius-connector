<?php

namespace StoreEngineFreemiusConnector;

use StoreEngine\Addons\Subscription\Classes\Subscription;
use StoreEngine\Classes\Customer;
use StoreEngine\Classes\Order;
use StoreEngine\Classes\Price;
use StoreEngine\Utils\Helper;
use StoreEnginePro\Addons\LicenseManagement\Classes\License;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns mapped records into StoreEngine customers, subscriptions and
 * licenses. Idempotent: an existing subscription (matched by
 * `_freemius_subscription_id`, e.g. from the old one-shot importer) or
 * license (matched by key) is adopted instead of duplicated.
 */
final class Applier {

	const HOOK   = 'storeengine_freemius_connector/apply_batch';
	const OPTION = 'storeengine_freemius_connector_apply';
	const BATCH  = 20;

	public static function init(): void {
		add_action( self::HOOK, [ __CLASS__, 'batch' ] );
	}

	/* ------------------------------------------------------------------
	 * Background queue
	 * ------------------------------------------------------------------ */

	public static function state(): array {
		$state = get_option( self::OPTION, [] );

		return array_merge( [
			'running'  => false,
			'queue'    => [],
			'total'    => 0,
			'done'     => 0,
			'applied'  => 0,
			'skipped'  => 0,
			'errors'   => 0,
			'started_at'  => null,
			'finished_at' => null,
		], is_array( $state ) ? $state : [] );
	}

	public static function public_state(): array {
		$state = self::state();
		unset( $state['queue'] );

		return $state;
	}

	/** @param int[] $ids */
	public static function start( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

		update_option( self::OPTION, [
			'running'     => (bool) $ids,
			'queue'       => $ids,
			'total'       => count( $ids ),
			'done'        => 0,
			'applied'     => 0,
			'skipped'     => 0,
			'errors'      => 0,
			'started_at'  => Records::now(),
			'finished_at' => $ids ? null : Records::now(),
		], false );

		if ( $ids && function_exists( 'as_enqueue_async_action' ) ) {
			Jobs::enqueue( self::HOOK );
		}

		return self::public_state();
	}

	/** One chunk; skipped when another request is already running one. */
	public static function batch(): void {
		Jobs::with_lock( 'apply', [ __CLASS__, 'run_batch' ] );
	}

	public static function run_batch(): void {
		$state = self::state();
		if ( ! $state['running'] ) {
			return;
		}

		$chunk          = array_splice( $state['queue'], 0, self::BATCH );
		$state['done'] += count( $chunk );
		update_option( self::OPTION, $state, false );

		foreach ( $chunk as $id ) {
			$result = self::apply( (int) $id );
			$key    = is_wp_error( $result ) ? 'errors' : ( 'skipped' === $result ? 'skipped' : 'applied' );
			++$state[ $key ];
		}

		if ( ! $state['queue'] ) {
			$state['running']     = false;
			$state['finished_at'] = Records::now();
		}
		update_option( self::OPTION, $state, false );

		if ( $state['running'] ) {
			Jobs::enqueue( self::HOOK );
		}
	}

	/* ------------------------------------------------------------------
	 * One record
	 * ------------------------------------------------------------------ */

	/**
	 * @param bool $create False = link only: adopt an existing StoreEngine
	 *                     subscription/license, never create one.
	 *
	 * @return string|WP_Error 'applied' | 'skipped'
	 */
	public static function apply( int $record_id, bool $create = true ) {
		$record = Records::get( $record_id );
		if ( ! $record ) {
			return new WP_Error( 'freemius_record_missing', __( 'Record not found.', 'storeengine-freemius-connector' ) );
		}

		$skip = self::skip_reason( $record );
		if ( $skip ) {
			Records::update( $record_id, [ 'apply_state' => 'skipped', 'apply_error' => $skip ] );

			return 'skipped';
		}

		try {
			$result = Billing::quietly( static fn() => self::apply_record( $record, $create ) );
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'freemius_apply_failed', $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			Records::update( $record_id, [ 'apply_state' => 'error', 'apply_error' => $result->get_error_message() ] );

			return $result;
		}

		Records::update( $record_id, array_merge( $result, [ 'apply_state' => 'applied', 'apply_error' => null, 'review' => 'linked' ] ) );

		return 'applied';
	}

	private static function skip_reason( object $record ): string {
		if ( 'storeengine' === $record->billing ) {
			return __( 'Already billed by StoreEngine.', 'storeengine-freemius-connector' );
		}
		if ( 'replaced' === $record->status ) {
			return __( 'Replaced by a newer subscription on the same license.', 'storeengine-freemius-connector' );
		}
		if ( ! in_array( $record->status, (array) Settings::get_value( 'apply_statuses' ), true ) ) {
			return __( 'Status is excluded in the apply settings.', 'storeengine-freemius-connector' );
		}
		if ( ! $record->price_id || ! $record->product_id ) {
			return __( 'Plan is not mapped to a StoreEngine price.', 'storeengine-freemius-connector' );
		}
		if ( ! is_email( (string) $record->email ) ) {
			return $record->fs_user_id
				? __( 'No customer email.', 'storeengine-freemius-connector' )
				: __( 'Unassigned license: no Freemius customer owns it.', 'storeengine-freemius-connector' );
		}

		return '';
	}

	/**
	 * @return array|WP_Error Record columns to store.
	 */
	private static function apply_record( object $record, bool $create = true ) {
		$price = new Price( (int) $record->price_id );
		if ( ! $price->get_id() ) {
			return new WP_Error( 'freemius_price_missing', __( 'Mapped StoreEngine price no longer exists.', 'storeengine-freemius-connector' ) );
		}
		$product = Helper::get_product( (int) $record->product_id );
		if ( ! $product ) {
			return new WP_Error( 'freemius_product_missing', __( 'Mapped StoreEngine product no longer exists.', 'storeengine-freemius-connector' ) );
		}

		// Freemius bundles give every included product's license the SAME
		// key; a StoreEngine key is unique and tied to one product. The
		// bundle's license keeps the key, the others get a new key of their
		// own under it (see key_leader()).
		$leader  = self::key_leader( $record );
		$reissue = $leader && (int) $leader->id !== (int) $record->id;
		if ( $reissue && 'applied' !== $leader->apply_state && $create ) {
			// The bundle license first, so it — not a product — owns the key.
			self::apply( (int) $leader->id );
			$leader = Records::get( (int) $leader->id );
		}

		$user_id = self::ensure_user( $record );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$subscription = null;
		if ( $record->fs_subscription_id ) {
			$subscription = self::adopt_or_create_subscription( $record, $user_id, $product, $price, $create );
			if ( is_wp_error( $subscription ) ) {
				return $subscription;
			}
		}

		// License first: the status change below makes the license addon look
		// for this subscription's license, and it would mint a new key if ours
		// were not linked yet.
		$license = null;
		if ( $record->fs_license_id ) {
			$license = $reissue
				? self::create_reissued_license( $record, $user_id, $price, $subscription, $leader, $create )
				: self::adopt_or_create_license( $record, $user_id, $price, $subscription, $create );
			if ( is_wp_error( $license ) ) {
				return $license;
			}
		}

		// Status + dates from Freemius (normal transitions, so the scheduler
		// and license hooks see a consistent state), then the license again so
		// Freemius's expiry/quota win over anything a hook changed.
		if ( $subscription ) {
			Reconciler::mirror_subscription( $subscription, $record );
		}
		if ( $license ) {
			Reconciler::mirror_license( $license, $record, $subscription );
		}

		return [
			'user_id'            => $user_id,
			'se_subscription_id' => $subscription ? $subscription->get_id() : null,
			'se_license_id'      => $license ? $license->get_id() : null,
			'key_reissued'       => $reissue && $license ? 1 : 0,
		];
	}

	/**
	 * Find the customer by email, or create one. Takes any row with email,
	 * first_name, last_name and fs_user_id (a record or a staged user).
	 *
	 * @return int|WP_Error
	 */
	public static function ensure_user( object $record ) {
		$user = get_user_by( 'email', $record->email );

		if ( ! $user ) {
			$base     = sanitize_user( strtolower( strstr( $record->email, '@', true ) ), true );
			$base     = $base ? $base : 'customer';
			$username = $base;
			$i        = 1;
			while ( username_exists( $username ) ) {
				$username = $base . ++$i;
			}

			$customer = new Customer();
			$customer->set_username( $username );
			$customer->set_first_name( (string) $record->first_name );
			$customer->set_last_name( (string) $record->last_name );
			$customer->set_email( $record->email );
			$customer->set_password( wp_generate_password( 24 ) );
			// Keep the date they became a customer in Freemius.
			$fs_user = ! empty( $record->fs_user_id ) ? Records::get_user( (int) $record->fs_user_id ) : null;
			$joined  = ! empty( $record->created_at ) ? $record->created_at : ( $fs_user && $fs_user->created_at ? $fs_user->created_at : '' );
			if ( $joined ) {
				$customer->set_user_registered_date( $joined );
			}
			$customer->save();

			if ( ! $customer->get_id() ) {
				return new WP_Error( 'freemius_user_failed', __( 'Could not create the customer account.', 'storeengine-freemius-connector' ) );
			}

			$user = get_user_by( 'id', $customer->get_id() );
			if ( $user ) {
				$user->add_role( 'storeengine_customer' );
			}
		}

		if ( ! $user ) {
			return new WP_Error( 'freemius_user_failed', __( 'Could not create the customer account.', 'storeengine-freemius-connector' ) );
		}

		if ( $record->fs_user_id ) {
			update_user_meta( $user->ID, '_freemius_user_id', (int) $record->fs_user_id );
		}

		return (int) $user->ID;
	}

	private static function find_subscription_id( object $record ): int {
		if ( $record->se_subscription_id && Billing::find_subscription( (int) $record->se_subscription_id ) ) {
			return (int) $record->se_subscription_id;
		}

		return self::subscription_id_by_fs( (int) $record->fs_subscription_id );
	}

	/** StoreEngine subscription carrying `_freemius_subscription_id` (old importer or the connector). */
	public static function subscription_id_by_fs( int $fs_subscription_id ): int {
		if ( ! $fs_subscription_id ) {
			return 0;
		}

		global $wpdb;

		// Same lookup the legacy importer uses; restricted to subscription
		// entities because it also stamped this meta on payment orders.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT om.order_id FROM {$wpdb->prefix}storeengine_orders_meta om
			INNER JOIN {$wpdb->prefix}storeengine_orders o ON o.id = om.order_id AND o.type = 'subscription'
			WHERE om.meta_key = '_freemius_subscription_id' AND om.meta_value = %d
			ORDER BY om.order_id DESC LIMIT 1",
			$fs_subscription_id
		) );
	}

	/**
	 * For a key shared by several Freemius licenses (a bundle), the purchase
	 * that keeps the original key: the license on a bundle-type product,
	 * else the first one with a real pricing, else the first one. Null when
	 * the key is not shared.
	 */
	public static function key_leader( object $record ): ?object {
		if ( ! $record->fs_license_id || empty( $record->license_key ) ) {
			return null;
		}

		global $wpdb;
		$table = Database::records_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$group = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE license_key = %s AND status <> 'replaced' ORDER BY id ASC", (string) $record->license_key ) );
		$fs_licenses = array_unique( array_map( static fn( $r ) => (int) $r->fs_license_id, $group ) );
		if ( count( $fs_licenses ) < 2 ) {
			return null;
		}

		$bundles = Settings::bundle_product_ids();
		foreach ( $group as $r ) {
			if ( in_array( (int) $r->fs_product_id, $bundles, true ) ) {
				return $r;
			}
		}
		foreach ( $group as $r ) {
			if ( $r->fs_pricing_id && ! Records::is_plan_key( $r->fs_pricing_id ) ) {
				return $r;
			}
		}

		return $group[0];
	}

	/**
	 * A bundled product's license: same customer, expiry and site limit as in
	 * Freemius, but a NEW key (StoreEngine keys are unique per product), as a
	 * child of the bundle's license.
	 *
	 * @return License|WP_Error|null
	 */
	private static function create_reissued_license( object $record, int $user_id, Price $price, ?Subscription $subscription, object $leader, bool $create ) {
		$license = null;
		if ( $record->se_license_id ) {
			try {
				$found   = new License( (int) $record->se_license_id );
				$license = $found->get_id() ? $found : null;
			} catch ( \Throwable $e ) {
				$license = null;
			}
		}

		if ( ! $license ) {
			if ( ! $create ) {
				return null;
			}
			$license = new License();
			// No key set: License::save() generates one with the price's key format.
			$license->set_enable_whitelist( false );
			$license->set_domain_whitelist( [] );
			$license->set_activation_count( 0 );
			$license->set_status( 'active' );
			$license->set_created_at( $record->started_at ? $record->started_at : Records::now() );
		}

		$license->set_order_id( $subscription ? $subscription->get_id() : null );
		$license->set_customer_id( $user_id );
		$license->set_product_id( (int) $record->product_id );
		$license->set_price_id( $price->get_id() );
		if ( ! empty( $leader->se_license_id ) ) {
			$license->set_parent_license_id( (int) $leader->se_license_id );
		}
		$license->set_updated_at( Records::now() );
		$license->save();

		if ( ! $license->get_id() || $license->get_license_key() === $record->license_key ) {
			return new WP_Error( 'freemius_license_failed', __( 'Could not create a new license for this bundled product.', 'storeengine-freemius-connector' ) );
		}

		Reconciler::mirror_license( $license, $record, $subscription );

		return $license;
	}

	public static function license_id_by_key( string $key ): int {
		if ( '' === $key ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}storeengine_licenses WHERE license_key = %s LIMIT 1", $key ) );
	}

	/** @return Subscription|WP_Error */
	private static function adopt_or_create_subscription( object $record, int $user_id, $product, Price $price, bool $create = true ) {
		$existing_id = self::find_subscription_id( $record );

		if ( ! $existing_id && ! $create ) {
			return new WP_Error( 'freemius_nothing_to_link', __( 'No existing StoreEngine subscription to link.', 'storeengine-freemius-connector' ) );
		}

		if ( $existing_id ) {
			$subscription = Billing::find_subscription( $existing_id );
			if ( ! $subscription ) {
				return new WP_Error( 'freemius_sub_unreadable', __( 'Existing subscription could not be loaded.', 'storeengine-freemius-connector' ) );
			}
			$subscription->add_order_note( __( 'Adopted by Freemius Connector — billing stays with Freemius.', 'storeengine-freemius-connector' ) );
		} else {
			$subscription = self::create_subscription( $record, $user_id, $product, $price );
			if ( is_wp_error( $subscription ) ) {
				return $subscription;
			}
		}

		if ( ! $subscription->get_customer_id() ) {
			$subscription->set_customer_id( $user_id );
		}
		$subscription->set_payment_method( Billing::METHOD );
		$subscription->set_payment_method_title( __( 'Billed via Freemius', 'storeengine-freemius-connector' ) );
		$subscription->set_requires_manual_renewal( false );
		$subscription->update_meta_data( '_freemius_subscription_id', (int) $record->fs_subscription_id );
		$subscription->update_meta_data( '_freemius_license_id', (int) $record->fs_license_id );
		$subscription->update_meta_data( '_freemius_user_id', (int) $record->fs_user_id );
		$subscription->update_meta_data( '_freemius_plan_id', (int) $record->fs_plan_id );
		$subscription->update_meta_data( '_freemius_pricing_id', (int) $record->fs_pricing_id );
		$subscription->update_meta_data( '_freemius_gateway', (string) $record->gateway );
		if ( ! $subscription->get_meta( '_freemius_connector_applied_at' ) ) {
			$subscription->update_meta_data( '_freemius_connector_applied_at', time() );
		}
		$subscription->save();

		return $subscription;
	}

	/** @return Subscription|WP_Error */
	private static function create_subscription( object $record, int $user_id, $product, Price $price ) {
		$cycle  = (int) $record->billing_cycle;
		$amount = null !== $record->amount ? (float) $record->amount : $price->get_price();
		$user   = get_user_by( 'id', $user_id );

		[ $duration, $duration_type ] = 0 === $cycle % 12 && $cycle ? [ $cycle / 12, 'year' ] : [ max( 1, $cycle ), 'month' ];

		$subscription = new Subscription();
		$subscription->set_order_key( Order::generate_order_key() );
		// New objects record no status transition on first save, so no
		// emails / license creation fire here; mirror_subscription() then
		// moves it to the real status.
		$subscription->set_status( 'pending' );
		$subscription->set_customer_id( $user_id );
		$subscription->set_order_email( $record->email );
		$subscription->set_billing_email( $record->email );
		$subscription->set_billing_first_name( $user ? $user->first_name : (string) $record->first_name );
		$subscription->set_billing_last_name( $user ? $user->last_name : (string) $record->last_name );
		$subscription->set_currency( $record->currency ? strtoupper( $record->currency ) : Helper::get_settings( 'store_currency', 'USD' ) );
		$subscription->set_total( $amount );
		$subscription->set_created_via( 'freemius-connector' );
		$subscription->set_payment_method( Billing::METHOD );
		$subscription->set_payment_method_title( __( 'Billed via Freemius', 'storeengine-freemius-connector' ) );

		$started = $record->started_at ? $record->started_at : Records::now();
		$subscription->set_date_created_gmt( $started );
		$subscription->set_date_paid_gmt( $started );
		$subscription->set_start_date( $started );
		$subscription->save();

		if ( ! $subscription->get_id() ) {
			return new WP_Error( 'freemius_sub_failed', __( 'Could not create the subscription.', 'storeengine-freemius-connector' ) );
		}

		$item = new Order\OrderItemProduct();
		$item->set_product_id( $product->get_id() );
		$item->set_price_id( $price->get_id() );
		$item->set_product_type( $product->get_type() );
		$item->set_shipping_type( 'digital' );
		$item->set_digital_auto_complete( $product->auto_complete_digital() );
		$item->set_price( $amount );
		$item->set_quantity( 1 );
		$item->set_subtotal( $amount );
		$item->set_total( $amount );
		$item->set_price_name( $price->get_name() );
		$item->set_price_type( 'subscription' );
		$item->set_payment_duration( $duration );
		$item->set_payment_duration_type( $duration_type );
		// The license is linked by the connector; this flag lets the license
		// addon (de)activate it on later status changes like any other.
		$item->update_meta_data( '_has_license', 'yes' );
		$item->update_meta_data( '_freemius_pricing_id', (int) $record->fs_pricing_id );
		$subscription->add_item( $item );
		$subscription->save();

		return $subscription;
	}

	/** @return License|WP_Error|null */
	private static function adopt_or_create_license( object $record, int $user_id, Price $price, ?Subscription $subscription, bool $create = true ) {
		$license = null;

		if ( $record->se_license_id ) {
			$found = new License( (int) $record->se_license_id );
			$license = $found->get_id() ? $found : null;
		}

		$key = self::license_key( $record );

		if ( ! $license && $key ) {
			$id = self::license_id_by_key( $key );
			if ( $id ) {
				$license = new License( $id );
			}
		}

		if ( ! $license && ! $create ) {
			return null;
		}

		if ( ! $license ) {
			if ( ! $key ) {
				return new WP_Error( 'freemius_license_key', __( 'Could not read the license key from Freemius.', 'storeengine-freemius-connector' ) );
			}

			$license = new License();
			$license->set_license_key( $key );
			$license->set_enable_whitelist( false );
			$license->set_domain_whitelist( [] );
			$license->set_activation_count( (int) $record->license_activated );
			$license->set_status( 'active' );
			$license->set_created_at( $record->started_at ? $record->started_at : Records::now() );
		}

		$license->set_order_id( $subscription ? $subscription->get_id() : null );
		$license->set_customer_id( $user_id );
		$license->set_product_id( (int) $record->product_id );
		$license->set_price_id( $price->get_id() );
		$license->set_updated_at( Records::now() );
		$license->save();

		if ( ! $license->get_id() ) {
			return new WP_Error( 'freemius_license_failed', __( 'Could not save the license.', 'storeengine-freemius-connector' ) );
		}

		Reconciler::mirror_license( $license, $record, $subscription );

		return $license;
	}

	/** Freemius license secret: from the staged license, else from the API. */
	private static function license_key( object $record ): string {
		if ( ! empty( $record->license_key ) ) {
			return (string) $record->license_key;
		}

		$raw = $record->raw ? json_decode( $record->raw ) : null;
		if ( $raw && ! empty( $raw->secret_key ) && (int) ( $raw->id ?? 0 ) === (int) $record->fs_license_id ) {
			return (string) $raw->secret_key;
		}

		$lic = ( new FreemiusClient() )->license( (int) $record->fs_product_id, (int) $record->fs_license_id );

		return is_wp_error( $lic ) ? '' : (string) ( $lic->secret_key ?? '' );
	}
}
