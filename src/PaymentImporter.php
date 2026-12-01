<?php

namespace StoreEngineFreemiusConnector;

use StoreEngine\Classes\Order;
use StoreEngine\Classes\OrderStatus\OrderStatus;
use StoreEngine\Classes\Price;
use StoreEngine\Classes\Refund;
use StoreEngine\Integrations\AbstractIntegration;
use StoreEngine\Utils\Helper;
use StoreEnginePro\Addons\LicenseManagement\Classes\License;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports Freemius payment history: each payment becomes a completed
 * StoreEngine order for the mapped price, each refund a StoreEngine refund
 * on that order. Ported from StoreEngine Pro's old Freemius import, with:
 *
 *  - the same `_freemius_order_id` marker, so anything that import created is
 *    recognised and skipped;
 *  - order status hooks silenced (no conversion tracking, license minting or
 *    mails for historical orders) — the old import removed those hooks for
 *    the whole request;
 *  - orders linked to the subscription: the first payment becomes its parent
 *    order, renewals are stored as renewal orders.
 */
final class PaymentImporter {

	/**
	 * @return string|WP_Error 'imported' | 'skipped'
	 */
	public static function import( int $payment_row_id ) {
		$row = Payments::get( $payment_row_id );
		if ( ! $row ) {
			return new WP_Error( 'freemius_payment_missing', __( 'Payment not found.', 'storeengine-freemius-connector' ) );
		}

		// Re-check right before writing: another run may have imported it.
		$existing = Reviewer::order_id_for_payment( (int) $row->fs_payment_id );
		if ( $existing ) {
			Payments::update( (int) $row->id, [ 'review' => 'exists', 'se_order_id' => $existing, 'apply_state' => 'skipped', 'apply_error' => __( 'Already in StoreEngine.', 'storeengine-freemius-connector' ) ] );

			return 'skipped';
		}

		try {
			$result = Billing::silenced( static fn() => 'refund' === $row->type ? self::import_refund( $row ) : self::import_payment( $row ) );
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'freemius_payment_failed', $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			Payments::update( (int) $row->id, [ 'apply_state' => 'error', 'apply_error' => $result->get_error_message() ] );

			return $result;
		}

		if ( is_string( $result ) ) {
			Payments::update( (int) $row->id, [ 'apply_state' => 'skipped', 'apply_error' => $result ] );

			return 'skipped';
		}

		Payments::update( (int) $row->id, [ 'apply_state' => 'applied', 'apply_error' => null, 'review' => 'exists', 'se_order_id' => (int) $result ] );

		return 'imported';
	}

	/**
	 * @return int|string|WP_Error Order id, a skip reason, or an error.
	 */
	private static function import_payment( object $row ) {
		if ( ! $row->price_id ) {
			return __( 'Plan is not mapped to a StoreEngine price.', 'storeengine-freemius-connector' );
		}

		$price = new Price( (int) $row->price_id );
		if ( ! $price->get_id() ) {
			return new WP_Error( 'freemius_price_missing', __( 'Mapped StoreEngine price no longer exists.', 'storeengine-freemius-connector' ) );
		}
		$product = Helper::get_product( $price->get_product_id() );
		if ( ! $product ) {
			return new WP_Error( 'freemius_product_missing', __( 'Mapped StoreEngine product no longer exists.', 'storeengine-freemius-connector' ) );
		}

		$user = Records::get_user( (int) $row->fs_user_id );
		if ( ! is_email( (string) $row->email ) && ! $user ) {
			return __( 'No customer email.', 'storeengine-freemius-connector' );
		}
		$user_id = Applier::ensure_user( (object) [
			'email'      => $row->email ? $row->email : $user->email,
			'first_name' => $user ? $user->first_name : '',
			'last_name'  => $user ? $user->last_name : '',
			'fs_user_id' => $row->fs_user_id,
		] );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		$wp_user = get_user_by( 'id', $user_id );

		$created = $row->created ? $row->created : Records::now();
		$gross   = (float) $row->gross;
		$vat     = (float) $row->vat;
		$cycle   = (int) $row->billing_cycle;

		$order = new Order();
		$order->set_order_key( Order::generate_order_key() );
		// Set before the first save: a new order records no status change,
		// so no paid/completed side effects fire for history.
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_paid_status( 'paid' );
		$order->set_customer_id( $user_id );
		$order->set_currency( $row->currency ? $row->currency : 'USD' );
		$order->set_order_email( $wp_user ? $wp_user->user_email : $row->email );
		$order->set_billing_email( $wp_user ? $wp_user->user_email : $row->email );
		$order->set_billing_first_name( $wp_user ? $wp_user->first_name : '' );
		$order->set_billing_last_name( $wp_user ? $wp_user->last_name : '' );
		if ( $row->country_code ) {
			$order->set_billing_country( $row->country_code );
		}
		$order->set_payment_method( Billing::METHOD );
		$order->set_payment_method_title( $row->gateway ? sprintf( 'Freemius (%s)', $row->gateway ) : 'Freemius' );
		if ( $row->external_id ) {
			$order->set_transaction_id( $row->external_id );
		}
		$order->set_created_via( 'freemius-connector' );
		$order->set_date_created_gmt( $created );
		$order->set_order_placed_date_gmt( $created );
		$order->set_date_paid_gmt( $created );
		$order->set_date_completed_gmt( $created );
		$order->set_cart_tax( $vat );
		$order->set_total( $gross + $vat );

		$order->update_meta_data( '_freemius_order_id', (int) $row->fs_payment_id );
		$order->update_meta_data( '_freemius_subscription_id', (int) $row->fs_subscription_id );
		$order->update_meta_data( '_freemius_license_id', (int) $row->fs_license_id );
		$order->update_meta_data( '_freemius_user_id', (int) $row->fs_user_id );
		$order->update_meta_data( '_freemius_gateway', (string) $row->gateway );
		$order->update_meta_data( '_freemius_gross_amount', $gross );
		// Freemius's processing fee is the seller's cost, not part of what the customer paid.
		$order->update_meta_data( '_freemius_gateway_fee', (float) $row->gateway_fee );
		if ( $row->coupon_id ) {
			$order->update_meta_data( '_freemius_coupon_id', (int) $row->coupon_id );
		}
		if ( $row->source ) {
			$order->update_meta_data( '_freemius_order_source', (string) $row->source );
		}

		$subscription = null;
		if ( $row->fs_subscription_id ) {
			$record       = Records::find_by( 'fs_subscription_id', (int) $row->fs_subscription_id );
			$sub_id       = $record && $record->se_subscription_id ? (int) $record->se_subscription_id : Applier::subscription_id_by_fs( (int) $row->fs_subscription_id );
			$subscription = Billing::find_subscription( $sub_id );
		}
		if ( $subscription && $row->is_renewal ) {
			$order->update_meta_data( '_subscription_renewal', $subscription->get_id() );
			$order->update_meta_data( '_subscription_id', $subscription->get_id() );
		}

		$order->save();
		if ( ! $order->get_id() ) {
			return new WP_Error( 'freemius_order_failed', __( 'Could not create the order.', 'storeengine-freemius-connector' ) );
		}

		$item = new Order\OrderItemProduct();
		$item->set_product_id( $product->get_id() );
		$item->set_price_id( $price->get_id() );
		$item->set_product_type( $product->get_type() );
		$item->set_shipping_type( 'digital' );
		$item->set_digital_auto_complete( $product->auto_complete_digital() );
		$item->set_price( $gross );
		$item->set_quantity( 1 );
		$item->set_subtotal( $gross );
		$item->set_total( $gross );
		$item->set_price_name( $price->get_name() );
		$item->set_price_type( $price->get_type() );
		if ( $cycle ) {
			$item->set_payment_duration( 0 === $cycle % 12 ? $cycle / 12 : $cycle );
			$item->set_payment_duration_type( 0 === $cycle % 12 ? 'year' : 'month' );
		}
		$item->update_meta_data( '_freemius_pricing_id', (int) $row->fs_pricing_id );
		$order->add_item( $item );

		if ( $vat > 0 ) {
			$tax   = new Order\OrderItemTax();
			$label = $row->vat_id ? sprintf( 'Freemius VAT (%s)', $row->vat_id ) : 'Freemius VAT';
			$tax->set_name( $label );
			$tax->set_label( $label );
			$tax->set_tax_total( $vat );
			$order->add_item( $tax );
		}

		$order->save();

		// First payment of a subscription = its parent order.
		if ( $subscription && ! $row->is_renewal && ! $subscription->get_parent_order_id() ) {
			$subscription->set_parent_order_id( $order->get_id() );
			$subscription->save();
		}

		// Lifetime / one-off license bought with this payment.
		if ( $row->fs_license_id && class_exists( License::class ) ) {
			$record = Records::find_by( 'fs_license_id', (int) $row->fs_license_id );
			if ( $record && $record->se_license_id && ! $record->fs_subscription_id ) {
				$license = new License( (int) $record->se_license_id );
				if ( $license->get_id() && ! $license->get_order_id() ) {
					$license->set_order_id( $order->get_id() );
					$license->save();
				}
			}
		}

		// One-time prices: run the price's integrations (course / membership
		// access …) as the old import did. Subscriptions get theirs from the
		// subscription itself.
		if ( 'subscription' !== $price->get_type() && class_exists( AbstractIntegration::class ) ) {
			try {
				foreach ( Helper::get_integrations_by_price_id( $price->get_id() ) as $integration ) {
					$handler = AbstractIntegration::get_integration( $integration->get_provider() );
					if ( $handler ) {
						$handler->run_integration( $item, $order );
					}
				}
			} catch ( \Throwable $e ) {
				$order->add_order_note( sprintf(
					/* translators: %s: error. */
					__( 'Freemius Connector: integration did not run (%s).', 'storeengine-freemius-connector' ),
					$e->getMessage()
				) );
			}
		}

		return $order->get_id();
	}

	/**
	 * @return int|string|WP_Error Refund id, a skip reason, or an error.
	 */
	private static function import_refund( object $row ) {
		$parent_id = $row->bound_payment_id ? Reviewer::order_id_for_payment( (int) $row->bound_payment_id ) : 0;
		if ( ! $parent_id ) {
			return __( 'The refunded payment is not in StoreEngine (import payments first).', 'storeengine-freemius-connector' );
		}

		$refund = new Refund();
		$refund->set_parent_order_id( $parent_id );
		$refund->set_amount( (float) $row->gross );
		$refund->set_reason( (string) $row->refund_reason );
		if ( $row->created ) {
			$refund->set_date_created_gmt( $row->created );
		}
		$refund->update_meta_data( '_freemius_order_id', (int) $row->fs_payment_id );
		$refund->save();

		if ( ! $refund->get_id() ) {
			return new WP_Error( 'freemius_refund_failed', __( 'Could not create the refund.', 'storeengine-freemius-connector' ) );
		}

		return $refund->get_id();
	}
}
