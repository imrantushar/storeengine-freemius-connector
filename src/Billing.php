<?php

namespace StoreEngineFreemiusConnector;

use StoreEngine\Addons\Subscription\Classes\Subscription;
use StoreEngine\Classes\AbstractOrder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subscriptions whose payment method is `freemius` are billed by Freemius,
 * not by StoreEngine. This class keeps StoreEngine from treating them as
 * manual renewals (which would put them on hold), from charging them, and
 * from offering customer actions that only make sense for StoreEngine
 * billing (cancel, pay early, change card). Uses only existing core filters.
 */
final class Billing {

	const METHOD = 'freemius';

	/** True while the connector itself is writing — lifts the customer-side guards. */
	public static bool $syncing = false;

	public static function init(): void {
		add_filter( 'storeengine/subscription/is_manual', [ __CLASS__, 'is_manual' ], 20, 2 );
		add_filter( 'storeengine/subscription/payment_gateway_supports', [ __CLASS__, 'supports' ], 20, 3 );
		add_filter( 'storeengine/subscription/payment_method_to_display', [ __CLASS__, 'method_to_display' ], 20, 2 );

		add_filter( 'storeengine/subscriptions/can_user_renew_early', [ __CLASS__, 'deny_for_freemius' ], 20, 2 );
		add_filter( 'storeengine/subscriptions/can_renew_early_via_checkout', [ __CLASS__, 'deny_for_freemius' ], 20, 2 );
		add_filter( 'storeengine/subscription/can_change_payment_method', [ __CLASS__, 'deny_for_freemius' ], 20, 2 );
		add_filter( 'storeengine/dashboard/subscription/actions', [ __CLASS__, 'customer_actions' ], 20, 2 );

		// A Freemius renewal order is settled by the sync, never paid in StoreEngine checkout.
		add_filter( 'storeengine/order_needs_payment', [ __CLASS__, 'order_needs_payment' ], 20, 2 );

		// Freemius emails these customers about their billing. StoreEngine's own
		// reminders ("upcoming charge", "renewal reminder", …) would describe
		// charges StoreEngine never makes, so they are neither scheduled nor sent.
		add_filter( 'pre_as_schedule_single_action', [ __CLASS__, 'skip_reminder' ], 10, 4 );
		add_action( 'action_scheduler_before_execute', [ __CLASS__, 'guard_scheduled_mail' ], 1 );
		add_action( 'action_scheduler_after_execute', [ __CLASS__, 'release_scheduled_mail' ], 99 );
		add_action( 'action_scheduler_failed_execution', [ __CLASS__, 'release_scheduled_mail' ], 99 );
	}

	/** StoreEngine subscription reminder emails (Action Scheduler hooks). */
	const REMINDER_HOOKS = [
		'storeengine/subscription/upcoming_charge',
		'storeengine/subscription/renewal_reminder',
		'storeengine/subscription/renewal_invoice',
		'storeengine/subscription/renewal_overdue',
		'storeengine/subscription/trial_ending_soon',
	];

	private static bool $mail_blocked = false;

	private static function freemius_subscription_in( $args ): bool {
		$id = is_array( $args ) ? absint( $args['subscription_id'] ?? ( $args[0] ?? 0 ) ) : 0;

		return $id && self::is_freemius( self::find_subscription( $id ) );
	}

	/**
	 * @param mixed  $pre  Null to schedule normally.
	 * @param int    $timestamp
	 * @param string $hook
	 * @param array  $args
	 * @return mixed 0 = skip scheduling.
	 */
	public static function skip_reminder( $pre, $timestamp, $hook, $args ) {
		if ( null !== $pre || ! in_array( $hook, self::REMINDER_HOOKS, true ) ) {
			return $pre;
		}

		return self::freemius_subscription_in( $args ) ? 0 : $pre;
	}

	/**
	 * Any StoreEngine subscription job running for a Freemius-billed
	 * subscription sends no email — also covers reminders queued before
	 * the subscription was linked to Freemius.
	 */
	public static function guard_scheduled_mail( $action_id ): void {
		if ( ! class_exists( '\\ActionScheduler' ) ) {
			return;
		}

		try {
			$action = \ActionScheduler::store()->fetch_action( $action_id );
		} catch ( \Throwable $e ) {
			return;
		}

		if ( ! $action || 0 !== strpos( (string) $action->get_hook(), 'storeengine/subscription/' ) || ! self::freemius_subscription_in( $action->get_args() ) ) {
			return;
		}

		self::$mail_blocked = true;
		add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
	}

	public static function release_scheduled_mail(): void {
		if ( self::$mail_blocked ) {
			self::$mail_blocked = false;
			remove_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
		}
	}

	public static function is_freemius( $order ): bool {
		return $order instanceof AbstractOrder && self::METHOD === $order->get_payment_method();
	}

	public static function is_manual( bool $is_manual, $subscription ): bool {
		return self::is_freemius( $subscription ) ? false : $is_manual;
	}

	public static function supports( bool $supports, string $feature, $subscription ): bool {
		if ( ! self::is_freemius( $subscription ) ) {
			return $supports;
		}

		// The scheduler checks `gateway_scheduled_payments`: true means "the
		// gateway takes the payment itself", so no on-hold, no manual renewal.
		return in_array( $feature, [ 'products', 'subscriptions', 'gateway_scheduled_payments', 'subscription_cancellation', 'subscription_reactivation', 'subscription_suspension' ], true );
	}

	public static function method_to_display( $label, $subscription ) {
		return self::is_freemius( $subscription ) ? __( 'Billed via Freemius', 'storeengine-freemius-connector' ) : $label;
	}

	public static function deny_for_freemius( $allowed, $subscription ) {
		return self::is_freemius( $subscription ) ? false : $allowed;
	}

	public static function customer_actions( array $actions, $subscription ): array {
		if ( ! self::is_freemius( $subscription ) ) {
			return $actions;
		}

		unset( $actions['cancel'], $actions['change_payment_method'], $actions['subscription_renewal_early'], $actions['resubscribe'] );

		$portal = (string) Settings::get_value( 'portal_url' );
		if ( $portal ) {
			$actions['freemius_portal'] = [
				'url'        => esc_url( $portal ),
				'name'       => __( 'Manage billing', 'storeengine-freemius-connector' ),
				'aria-label' => __( 'Manage this subscription’s billing in the Freemius customer portal', 'storeengine-freemius-connector' ),
			];
		}

		return $actions;
	}

	public static function order_needs_payment( $needs, $order ) {
		if ( self::$syncing ) {
			return $needs;
		}

		return self::is_freemius( $order ) ? false : $needs;
	}

	/**
	 * Run a bridge write without StoreEngine mailing the customer: Freemius
	 * already emails receipts and cancellations, and a migration must not
	 * send "subscription cancelled" or "new account" mails for old history.
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function quietly( callable $callback ) {
		$block = static fn() => true;
		add_filter( 'pre_wp_mail', $block, PHP_INT_MAX );
		$was           = self::$syncing;
		self::$syncing = true;

		try {
			return $callback();
		} finally {
			self::$syncing = $was;
			remove_filter( 'pre_wp_mail', $block, PHP_INT_MAX );
		}
	}

	/**
	 * quietly() plus no order status-transition hooks: importing order
	 * history must not fire paid-order side effects (conversion tracking,
	 * license minting, access grants, "order completed" mails). Same approach
	 * as StoreEngine Pro's POS importer.
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function silenced( callable $callback ) {
		global $wp_filter;
		$saved = [];
		foreach ( array_keys( (array) $wp_filter ) as $hook ) {
			$hook = (string) $hook;
			if (
				0 === strpos( $hook, 'storeengine/order_status_' )
				|| 0 === strpos( $hook, 'storeengine/order/status_' )
				|| in_array( $hook, [ 'storeengine/order/payment_status_changed', 'storeengine/order_payment_status_changed', 'storeengine/payment_complete' ], true )
			) {
				$saved[ $hook ] = $wp_filter[ $hook ];
				unset( $wp_filter[ $hook ] );
			}
		}

		try {
			return self::quietly( $callback );
		} finally {
			foreach ( $saved as $hook => $callbacks ) {
				$wp_filter[ $hook ] = $callbacks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	public static function find_subscription( int $se_subscription_id ): ?Subscription {
		if ( ! $se_subscription_id ) {
			return null;
		}

		try {
			$sub = Subscription::get_subscription( $se_subscription_id );
		} catch ( \Throwable $e ) {
			return null;
		}

		return $sub && $sub->get_id() ? $sub : null;
	}
}
