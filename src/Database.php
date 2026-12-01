<?php

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Database {

	const DB_VERSION = '1.2.0';

	/** Freemius catalogue cache: one row per pricing (plan + license quota). */
	public static function plans_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'storeengine_fs_plans';
	}

	/** Freemius users, so license-only rows can be given an email. */
	public static function users_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'storeengine_fs_users';
	}

	/** Freemius pricing × billing cycle → StoreEngine product + price. */
	public static function map_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'storeengine_fs_map';
	}

	/** One row per customer purchase (a subscription, or a license without one). */
	public static function records_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'storeengine_fs_records';
	}

	/** Freemius payments and refunds (order history). */
	public static function payments_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'storeengine_fs_payments';
	}

	public static function maybe_install( bool $force = false ): void {
		$current = get_option( 'storeengine_freemius_connector_db_version', '' );
		if ( ! $force && self::DB_VERSION === $current ) {
			return;
		}

		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$cc = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : '';

		$plans   = self::plans_table();
		$users   = self::users_table();
		$map     = self::map_table();
		$records = self::records_table();
		$payments = self::payments_table();

		dbDelta( "CREATE TABLE {$plans} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			fs_product_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			fs_plan_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			fs_pricing_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			plan_name VARCHAR(191) DEFAULT NULL,
			plan_title VARCHAR(191) DEFAULT NULL,
			licenses INT(11) DEFAULT NULL,
			monthly_price DECIMAL(19,4) DEFAULT NULL,
			annual_price DECIMAL(19,4) DEFAULT NULL,
			lifetime_price DECIMAL(19,4) DEFAULT NULL,
			currency VARCHAR(10) DEFAULT NULL,
			fetched_at DATETIME DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY fs_pricing_id (fs_pricing_id),
			KEY fs_plan_id (fs_plan_id)
		) {$cc};" );

		dbDelta( "CREATE TABLE {$users} (
			fs_user_id BIGINT(20) UNSIGNED NOT NULL,
			fs_product_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			email VARCHAR(190) DEFAULT NULL,
			first_name VARCHAR(191) DEFAULT NULL,
			last_name VARCHAR(191) DEFAULT NULL,
			marketing_allowed TINYINT(1) DEFAULT NULL,
			created_at DATETIME DEFAULT NULL,
			user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			review VARCHAR(20) DEFAULT NULL,
			PRIMARY KEY  (fs_user_id),
			KEY email (email),
			KEY review (review)
		) {$cc};" );

		dbDelta( "CREATE TABLE {$map} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			fs_product_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			fs_plan_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			fs_pricing_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			billing_cycle TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
			product_id BIGINT(20) UNSIGNED DEFAULT NULL,
			price_id BIGINT(20) UNSIGNED DEFAULT NULL,
			updated_at DATETIME DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY pricing_cycle (fs_pricing_id,billing_cycle)
		) {$cc};" );

		dbDelta( "CREATE TABLE {$records} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			fs_product_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			fs_user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_subscription_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_license_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_plan_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_pricing_id BIGINT(20) UNSIGNED DEFAULT NULL,
			billing_cycle TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
			plan_name VARCHAR(191) DEFAULT NULL,
			licenses INT(11) DEFAULT NULL,
			email VARCHAR(190) DEFAULT NULL,
			first_name VARCHAR(191) DEFAULT NULL,
			last_name VARCHAR(191) DEFAULT NULL,
			marketing_allowed TINYINT(1) DEFAULT NULL,
			gateway VARCHAR(40) DEFAULT NULL,
			amount DECIMAL(19,4) DEFAULT NULL,
			currency VARCHAR(10) DEFAULT NULL,
			failed_payments INT(11) NOT NULL DEFAULT 0,
			started_at DATETIME DEFAULT NULL,
			next_payment DATETIME DEFAULT NULL,
			trial_ends DATETIME DEFAULT NULL,
			canceled_at DATETIME DEFAULT NULL,
			license_expiration DATETIME DEFAULT NULL,
			license_quota INT(11) DEFAULT NULL,
			license_activated INT(11) DEFAULT NULL,
			license_cancelled TINYINT(1) NOT NULL DEFAULT 0,
			license_key VARCHAR(191) DEFAULT NULL,
			key_reissued TINYINT(1) NOT NULL DEFAULT 0,
			review VARCHAR(20) DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			billing VARCHAR(20) NOT NULL DEFAULT 'freemius',
			user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			product_id BIGINT(20) UNSIGNED DEFAULT NULL,
			price_id BIGINT(20) UNSIGNED DEFAULT NULL,
			se_subscription_id BIGINT(20) UNSIGNED DEFAULT NULL,
			se_license_id BIGINT(20) UNSIGNED DEFAULT NULL,
			apply_state VARCHAR(20) NOT NULL DEFAULT 'pending',
			apply_error TEXT DEFAULT NULL,
			last_synced_at DATETIME DEFAULT NULL,
			created_at DATETIME DEFAULT NULL,
			updated_at DATETIME DEFAULT NULL,
			raw LONGTEXT DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY fs_subscription_id (fs_subscription_id),
			KEY fs_license_id (fs_license_id),
			KEY fs_user_id (fs_user_id),
			KEY status (status),
			KEY billing (billing),
			KEY apply_state (apply_state),
			KEY plan_cycle (fs_pricing_id,billing_cycle),
			KEY email (email),
			KEY review (review),
			KEY license_key (license_key)
		) {$cc};" );

		dbDelta( "CREATE TABLE {$payments} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			fs_product_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			fs_payment_id BIGINT(20) UNSIGNED NOT NULL,
			type VARCHAR(20) NOT NULL DEFAULT 'payment',
			bound_payment_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_subscription_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_license_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_plan_id BIGINT(20) UNSIGNED DEFAULT NULL,
			fs_pricing_id BIGINT(20) UNSIGNED DEFAULT NULL,
			billing_cycle TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
			is_renewal TINYINT(1) NOT NULL DEFAULT 0,
			gross DECIMAL(19,4) NOT NULL DEFAULT 0,
			vat DECIMAL(19,4) NOT NULL DEFAULT 0,
			vat_id VARCHAR(64) DEFAULT NULL,
			gateway VARCHAR(40) DEFAULT NULL,
			gateway_fee DECIMAL(19,4) NOT NULL DEFAULT 0,
			currency VARCHAR(10) DEFAULT NULL,
			email VARCHAR(190) DEFAULT NULL,
			country_code VARCHAR(4) DEFAULT NULL,
			external_id VARCHAR(191) DEFAULT NULL,
			coupon_id BIGINT(20) UNSIGNED DEFAULT NULL,
			source VARCHAR(40) DEFAULT NULL,
			refund_reason TEXT DEFAULT NULL,
			created DATETIME DEFAULT NULL,
			price_id BIGINT(20) UNSIGNED DEFAULT NULL,
			product_id BIGINT(20) UNSIGNED DEFAULT NULL,
			review VARCHAR(20) DEFAULT NULL,
			apply_state VARCHAR(20) NOT NULL DEFAULT 'pending',
			apply_error TEXT DEFAULT NULL,
			se_order_id BIGINT(20) UNSIGNED DEFAULT NULL,
			raw LONGTEXT DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY fs_payment_id (fs_payment_id),
			KEY type_review (type,review),
			KEY fs_subscription_id (fs_subscription_id),
			KEY bound_payment_id (bound_payment_id),
			KEY plan_cycle (fs_pricing_id,billing_cycle)
		) {$cc};" );

		// 1.2.0: licenses staged without a pricing get a per-plan key so they can be mapped.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$records} r SET r.fs_pricing_id = %d + r.fs_plan_id,
				r.plan_name = COALESCE( NULLIF( r.plan_name, '' ), ( SELECT MAX(p.plan_title) FROM {$plans} p WHERE p.fs_plan_id = r.fs_plan_id ), '' )
			WHERE r.fs_pricing_id IS NULL AND r.fs_plan_id IS NOT NULL AND r.fs_subscription_id IS NULL",
			Records::PLAN_KEY_OFFSET
		) );
		// phpcs:enable

		update_option( 'storeengine_freemius_connector_db_version', self::DB_VERSION, false );
	}
}
