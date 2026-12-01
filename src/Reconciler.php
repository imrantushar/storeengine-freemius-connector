<?php

namespace StoreEngineFreemiusConnector;

use StoreEngine\Addons\Subscription\Classes\Subscription;
use StoreEngine\Addons\Subscription\Classes\Utils as SubscriptionUtils;
use StoreEngine\Classes\Order;
use StoreEnginePro\Addons\LicenseManagement\Classes\License;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Freemius is the source of truth for Freemius-billed customers. This class
 * re-reads a record from the Freemius API and mirrors it onto the linked
 * StoreEngine subscription + license: renewal payments, status, dates and
 * license expiry. Triggered by the webhook, the daily sweep, StoreEngine's
 * own scheduled-payment action and the admin "Sync" button.
 */
final class Reconciler {

	const DAILY_HOOK = 'storeengine_freemius_connector/daily_sync';
	const BATCH_HOOK = 'storeengine_freemius_connector/sync_batch';
	const BATCH_SIZE = 25;

	public static function init(): void {
		add_action( 'storeengine/subscription/scheduled_payment_' . Billing::METHOD, [ __CLASS__, 'on_scheduled_payment' ] );
		add_action( self::DAILY_HOOK, [ __CLASS__, 'daily' ] );
		add_action( self::BATCH_HOOK, [ __CLASS__, 'batch' ], 10, 1 );
	}

	/** Days StoreEngine's own renewal date trails Freemius's, so the webhook lands first. */
	public static function grace_seconds(): int {
		return (int) apply_filters( 'storeengine_freemius_connector/renewal_grace_seconds', 2 * DAY_IN_SECONDS );
	}

	/* ------------------------------------------------------------------
	 * Scheduling
	 * ------------------------------------------------------------------ */

	public static function schedule_daily(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::DAILY_HOOK, [], Fetcher::GROUP ) ) {
			return;
		}

		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::DAILY_HOOK, [], Fetcher::GROUP );
	}

	public static function unschedule_daily(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::DAILY_HOOK );
			as_unschedule_all_actions( self::BATCH_HOOK );
		}
	}

	public static function daily(): void {
		if ( Settings::is_connected() && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::BATCH_HOOK, [ 'after_id' => 0 ], Fetcher::GROUP );
		}
	}

	/**
	 * Re-sync records that can still change: live subscriptions, and
	 * cancelled ones whose paid term has not ended yet.
	 */
	public static function batch( $after_id = 0 ): void {
		global $wpdb;
		$table    = Database::records_table();
		$after_id = absint( is_array( $after_id ) ? ( $after_id['after_id'] ?? 0 ) : $after_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$table}
			WHERE id > %d AND billing = 'freemius' AND fs_subscription_id IS NOT NULL
			AND ( status IN ('active','trial','past_due') OR ( status = 'cancelled' AND ( license_expiration IS NULL OR license_expiration > %s ) ) )
			ORDER BY id ASC LIMIT %d",
			$after_id,
			gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			self::BATCH_SIZE
		) );

		foreach ( (array) $ids as $id ) {
			self::sync_record( (int) $id );
		}

		if ( count( (array) $ids ) === self::BATCH_SIZE ) {
			as_enqueue_async_action( self::BATCH_HOOK, [ 'after_id' => (int) end( $ids ) ], Fetcher::GROUP );
		}
	}

	/* ------------------------------------------------------------------
	 * Entry points
	 * ------------------------------------------------------------------ */

	/**
	 * StoreEngine's scheduler reached the renewal date of a Freemius-billed
	 * subscription and created a pending renewal order. Never charge — ask
	 * Freemius whether it already did and record that.
	 *
	 * @param Order $renewal_order
	 */
	public static function on_scheduled_payment( $renewal_order ): void {
		if ( ! $renewal_order instanceof Order ) {
			return;
		}

		$sub_id = absint( $renewal_order->get_meta( '_subscription_renewal' ) );
		$record = $sub_id ? Records::find_by( 'se_subscription_id', $sub_id ) : null;

		if ( ! $record ) {
			$renewal_order->add_order_note( __( 'Freemius Connector: no Freemius record is linked to this subscription; nothing was charged.', 'storeengine-freemius-connector' ) );

			return;
		}

		$result = self::sync_record( (int) $record->id );
		if ( is_wp_error( $result ) ) {
			$renewal_order->add_order_note( sprintf(
				/* translators: %s: error message. */
				__( 'Freemius Connector: could not check Freemius for this renewal (%s). It will be retried by the daily sync.', 'storeengine-freemius-connector' ),
				$result->get_error_message()
			) );
		}
	}

	/**
	 * Refresh one record from Freemius, then mirror it onto StoreEngine.
	 *
	 * @return true|WP_Error
	 */
	public static function sync_record( int $record_id ) {
		$record = Records::get( $record_id );
		if ( ! $record ) {
			return new WP_Error( 'freemius_record_missing', __( 'Record not found.', 'storeengine-freemius-connector' ) );
		}

		$client     = new FreemiusClient();
		$product_id = (int) $record->fs_product_id;

		if ( $record->fs_subscription_id ) {
			$sub = $client->subscription( $product_id, (int) $record->fs_subscription_id );
			if ( is_wp_error( $sub ) ) {
				return $sub;
			}
			Records::upsert_subscription( $product_id, $sub );
		}

		if ( $record->fs_license_id || ! empty( $sub->license_id ) ) {
			$lic = $client->license( $product_id, (int) ( $record->fs_license_id ?: $sub->license_id ) );
			if ( ! is_wp_error( $lic ) ) {
				Records::upsert_license( $product_id, $lic );
			}
		}

		$record = Records::get( $record_id );

		return Billing::quietly( static function () use ( $record, $client ) {
			if ( 'freemius' !== $record->billing ) {
				return true;
			}

			$subscription = Billing::find_subscription( (int) $record->se_subscription_id );

			if ( $subscription && Billing::is_freemius( $subscription ) ) {
				self::record_payments( $client, $record, $subscription );
				self::mirror_subscription( $subscription, Records::get( (int) $record->id ) );
			}

			if ( $record->se_license_id ) {
				$license = new License( (int) $record->se_license_id );
				if ( $license->get_id() ) {
					self::mirror_license( $license, $record, $subscription );
				}
			}

			Records::update( (int) $record->id, [ 'last_synced_at' => Records::now() ] );

			return true;
		} );
	}

	/**
	 * Webhook entry: find (or create) the record for the ids in the event,
	 * then sync it from the API. The payload itself is never trusted.
	 *
	 * @return true|WP_Error
	 */
	public static function sync_from_ids( int $fs_product_id, int $fs_subscription_id, int $fs_license_id ) {
		$record = $fs_subscription_id ? Records::find_by( 'fs_subscription_id', $fs_subscription_id ) : null;
		if ( ! $record && $fs_license_id ) {
			$record = Records::find_by( 'fs_license_id', $fs_license_id );
		}

		if ( ! $record ) {
			// A purchase made in Freemius after the first fetch — stage it.
			$client = new FreemiusClient();
			if ( $fs_subscription_id ) {
				$sub = $client->subscription( $fs_product_id, $fs_subscription_id );
				if ( is_wp_error( $sub ) ) {
					return $sub;
				}
				if ( ! empty( $sub->user_id ) && ! Records::get_user( (int) $sub->user_id ) ) {
					$user = $client->user( $fs_product_id, (int) $sub->user_id );
					if ( ! is_wp_error( $user ) ) {
						Records::upsert_user( $fs_product_id, $user );
					}
				}
				$id = Records::upsert_subscription( $fs_product_id, $sub );
			} elseif ( $fs_license_id ) {
				$lic = $client->license( $fs_product_id, $fs_license_id );
				if ( is_wp_error( $lic ) ) {
					return $lic;
				}
				if ( ! empty( $lic->user_id ) && ! Records::get_user( (int) $lic->user_id ) ) {
					$user = $client->user( $fs_product_id, (int) $lic->user_id );
					if ( ! is_wp_error( $user ) ) {
						Records::upsert_user( $fs_product_id, $user );
					}
				}
				Records::upsert_license( $fs_product_id, $lic );
				$found = Records::find_by( 'fs_license_id', $fs_license_id );
				$id    = $found ? (int) $found->id : 0;
			} else {
				return true;
			}

			return $id ? self::sync_record( $id ) : true;
		}

		return self::sync_record( (int) $record->id );
	}

	/* ------------------------------------------------------------------
	 * Mirroring
	 * ------------------------------------------------------------------ */

	/**
	 * Record each Freemius renewal payment made after the connector took the
	 * subscription over (older history stays in Freemius). Deduped by the
	 * Freemius payment id stored on the renewal order.
	 */
	private static function record_payments( FreemiusClient $client, object $record, Subscription $subscription ): void {
		$applied_at = (int) $subscription->get_meta( '_freemius_connector_applied_at' );
		if ( ! $applied_at ) {
			return;
		}

		$payments = $client->subscription_payments( (int) $record->fs_product_id, (int) $record->fs_subscription_id );
		if ( is_wp_error( $payments ) || ! $payments ) {
			return;
		}

		usort( $payments, static fn( $a, $b ) => strcmp( (string) ( $a->created ?? '' ), (string) ( $b->created ?? '' ) ) );

		foreach ( $payments as $payment ) {
			$type  = (string) ( $payment->type ?? 'payment' );
			$gross = (float) ( $payment->gross ?? 0 );
			$when  = strtotime( (string) ( $payment->created ?? '' ) . ' UTC' );

			if ( 'payment' !== $type || $gross <= 0 || ! $when || $when <= $applied_at ) {
				continue;
			}

			$payment_id = 'fs_' . (int) $payment->id;
			if ( self::payment_recorded( $payment_id ) ) {
				continue;
			}

			$renewal  = $subscription->get_last_order( 'all', 'renewal' );
			$reusable = $renewal && ! is_wp_error( $renewal ) && $renewal->has_status( 'pending_payment' );

			if ( ! $reusable ) {
				$renewal = SubscriptionUtils::create_renewal_order( $subscription );
				if ( is_wp_error( $renewal ) ) {
					$subscription->add_order_note( sprintf(
						/* translators: %s: error message. */
						__( 'Freemius Connector: could not record a Freemius renewal payment (%s).', 'storeengine-freemius-connector' ),
						$renewal->get_error_message()
					) );

					return;
				}
			}

			$renewal->set_payment_method( Billing::METHOD );
			$renewal->set_payment_method_title( __( 'Billed via Freemius', 'storeengine-freemius-connector' ) );
			$renewal->set_transaction_id( $payment_id );
			$renewal->update_meta_data( '_freemius_payment_id', $payment_id );
			$renewal->update_meta_data( '_freemius_subscription_id', (int) $record->fs_subscription_id );
			$renewal->save();

			// Order::payment_complete() moves the status but leaves paid_status
			// unpaid; mark_as_paid_force() runs the whole paid flow. The
			// subscription then advances (dates, reactivation) off that order.
			$renewal->mark_as_paid_force( __( 'Paid in Freemius.', 'storeengine-freemius-connector' ) );
			$subscription->payment_complete( $payment_id );
			$subscription->add_order_note( sprintf(
				/* translators: 1: amount, 2: Freemius payment id. */
				__( 'Renewal of %1$s recorded from Freemius (payment %2$s).', 'storeengine-freemius-connector' ),
				$gross,
				(int) $payment->id
			) );
		}
	}

	/**
	 * Uncached on purpose: Helper::get_order_id_by_meta() caches misses for a
	 * day, which would let the same Freemius payment be recorded twice.
	 */
	private static function payment_recorded( string $payment_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT order_id FROM {$wpdb->prefix}storeengine_orders_meta WHERE meta_key = '_freemius_payment_id' AND meta_value = %s LIMIT 1",
			$payment_id
		) );
	}

	/**
	 * The StoreEngine status a record should have.
	 */
	public static function target_status( object $record ): string {
		switch ( $record->status ) {
			case 'active':
			case 'trial':
			case 'past_due':
				return 'active';
			case 'cancelled':
			case 'replaced':
				$until = self::paid_until( $record );

				return $until && $until > time() ? 'pending_cancel' : 'cancelled';
			case 'expired':
				return 'expired';
		}

		return 'active';
	}

	/** End of the term the customer already paid for (license expiry, else next payment). */
	public static function paid_until( object $record ): int {
		foreach ( [ 'license_expiration', 'next_payment' ] as $field ) {
			if ( ! empty( $record->{$field} ) ) {
				return (int) strtotime( $record->{$field} . ' UTC' );
			}
		}

		return 0;
	}

	public static function mirror_subscription( Subscription $subscription, object $record ): void {
		$target = self::target_status( $record );

		if ( 'active' === $target ) {
			$next = ! empty( $record->next_payment ) ? strtotime( $record->next_payment . ' UTC' ) : 0;
			$subscription->set_next_payment_date( $next ? gmdate( 'Y-m-d H:i:s', $next + self::grace_seconds() ) : null );
			$subscription->set_end_date( null );
			if ( 'trial' === $record->status && ! empty( $record->trial_ends ) ) {
				$subscription->set_trial_end_date( $record->trial_ends );
			}
		} else {
			$until = self::paid_until( $record );
			$subscription->set_next_payment_date( null );
			if ( $until ) {
				$subscription->set_end_date( gmdate( 'Y-m-d H:i:s', $until ) );
			}
			if ( ! empty( $record->canceled_at ) ) {
				$subscription->set_cancelled_date( $record->canceled_at );
			}
		}

		$subscription->update_meta_data( '_freemius_next_payment', (string) $record->next_payment );
		$subscription->update_meta_data( '_freemius_status', (string) $record->status );

		if ( ! $subscription->has_status( $target ) ) {
			$subscription->set_status( $target, __( 'Synced from Freemius.', 'storeengine-freemius-connector' ) );
		}

		$subscription->save();
	}

	/**
	 * License follows Freemius: same expiry, same activation quota, and it
	 * stays usable until the paid term ends even after a cancellation.
	 */
	public static function mirror_license( License $license, object $record, ?Subscription $subscription ): void {
		$expires = $record->license_expiration ? $record->license_expiration : null;
		$license->set_expires_at( $expires );

		if ( null !== $record->license_quota ) {
			$license->set_activation_limit( (int) $record->license_quota );
		}

		$ended  = in_array( self::target_status( $record ), [ 'cancelled', 'expired' ], true ) && $record->fs_subscription_id;
		$status = ( $record->license_cancelled || $ended ) ? 'inactive' : 'active';

		if ( $license->get_status( 'edit' ) !== $status && 'revoked' !== $license->get_status( 'edit' ) ) {
			$license->set_status( $status );
		}

		$license->save();
	}
}
