<?php

namespace StoreEngineFreemiusConnector;


if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for the staging tables (records, users, plans).
 *
 * A record is one customer purchase: a Freemius subscription, or a license
 * that has no subscription (lifetime / one-off). Its `status` is derived from
 * Freemius data so customers can be filtered for campaigns:
 *
 *  active        subscription renewing normally
 *  trial         subscription still in its trial
 *  past_due      subscription with failed renewal payments
 *  cancelled     customer cancelled (canceled_at set) — may still have access
 *                until license_expiration
 *  expired       license expired
 *  lifetime      license without expiry and without subscription
 *  non_renewing  license with a future expiry but no subscription
 *  replaced      an old cancelled subscription superseded by a newer one on
 *                the same license (kept for history, skipped on apply)
 */
final class Records {

	const STATUSES = [ 'active', 'trial', 'past_due', 'cancelled', 'expired', 'lifetime', 'non_renewing', 'replaced' ];

	const APPLY_STATES = [ 'pending', 'applied', 'skipped', 'error' ];

	/**
	 * Licenses Freemius issues without a pricing (e.g. the per-product
	 * licenses of a bundle) are mapped per plan: their pricing key is this
	 * offset + the plan id, so they get their own row on the Map page.
	 */
	const PLAN_KEY_OFFSET = 9000000000000000;

	public static function plan_key( int $fs_plan_id ): int {
		return self::PLAN_KEY_OFFSET + $fs_plan_id;
	}

	public static function is_plan_key( $fs_pricing_id ): bool {
		return (int) $fs_pricing_id >= self::PLAN_KEY_OFFSET;
	}

	public static function plan_title( int $fs_plan_id ): string {
		global $wpdb;
		$table = Database::plans_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(plan_title) FROM {$table} WHERE fs_plan_id = %d", $fs_plan_id ) );
	}

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Normalise a Freemius date (UTC "Y-m-d H:i:s") or return null. */
	public static function dt( $value ): ?string {
		if ( empty( $value ) ) {
			return null;
		}

		$ts = strtotime( (string) $value . ' UTC' );

		return $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
	}

	private static function ts( $value ): int {
		return $value ? (int) strtotime( $value . ' UTC' ) : 0;
	}

	/* ------------------------------------------------------------------
	 * Plans + users
	 * ------------------------------------------------------------------ */

	public static function upsert_pricing( int $fs_product_id, object $plan, object $pricing ): void {
		global $wpdb;
		$table = Database::plans_table();

		$row = [
			'fs_product_id'  => $fs_product_id,
			'fs_plan_id'     => (int) $plan->id,
			'fs_pricing_id'  => (int) $pricing->id,
			'plan_name'      => (string) ( $plan->name ?? '' ),
			'plan_title'     => (string) ( $plan->title ?? $plan->name ?? '' ),
			'licenses'       => isset( $pricing->licenses ) ? (int) $pricing->licenses : null,
			'monthly_price'  => isset( $pricing->monthly_price ) ? (float) $pricing->monthly_price : null,
			'annual_price'   => isset( $pricing->annual_price ) ? (float) $pricing->annual_price : null,
			'lifetime_price' => isset( $pricing->lifetime_price ) ? (float) $pricing->lifetime_price : null,
			'currency'       => strtoupper( (string) ( $pricing->currency ?? 'usd' ) ),
			'fetched_at'     => self::now(),
		];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE fs_pricing_id = %d", $row['fs_pricing_id'] ) );
		if ( $id ) {
			$wpdb->update( $table, $row, [ 'id' => (int) $id ] );
		} else {
			$wpdb->insert( $table, $row );
		}
		// phpcs:enable
	}

	public static function get_pricing( int $fs_pricing_id ): ?object {
		global $wpdb;
		$table = Database::plans_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE fs_pricing_id = %d", $fs_pricing_id ) );

		return $row ?: null;
	}

	public static function upsert_user( int $fs_product_id, object $user ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->replace( Database::users_table(), [
			'fs_user_id'        => (int) $user->id,
			'fs_product_id'     => $fs_product_id,
			'email'             => sanitize_email( (string) ( $user->email ?? '' ) ),
			'first_name'        => (string) ( $user->first ?? '' ),
			'last_name'         => (string) ( $user->last ?? '' ),
			'marketing_allowed' => isset( $user->is_marketing_allowed ) ? (int) (bool) $user->is_marketing_allowed : null,
			'created_at'        => self::dt( $user->created ?? null ),
		] );
	}

	public static function get_user( int $fs_user_id ): ?object {
		global $wpdb;
		$table = Database::users_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE fs_user_id = %d", $fs_user_id ) );

		return $row ?: null;
	}

	/* ------------------------------------------------------------------
	 * Records
	 * ------------------------------------------------------------------ */

	public static function get( int $id ): ?object {
		global $wpdb;
		$table = Database::records_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );

		return $row ?: null;
	}

	public static function find_by( string $column, int $value ): ?object {
		if ( ! in_array( $column, [ 'fs_subscription_id', 'fs_license_id', 'se_subscription_id', 'se_license_id' ], true ) ) {
			return null;
		}

		global $wpdb;
		$table = Database::records_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$column} = %d ORDER BY id DESC LIMIT 1", $value ) );

		return $row ?: null;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = self::now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( Database::records_table(), $data, [ 'id' => $id ] );
	}

	/**
	 * Insert or refresh a record from a Freemius subscription (extended).
	 */
	public static function upsert_subscription( int $fs_product_id, object $sub ): int {
		$user    = ! empty( $sub->user_id ) ? self::get_user( (int) $sub->user_id ) : null;
		$pricing = ! empty( $sub->pricing_id ) ? self::get_pricing( (int) $sub->pricing_id ) : null;

		$row = [
			'fs_product_id'      => $fs_product_id,
			'fs_user_id'         => ! empty( $sub->user_id ) ? (int) $sub->user_id : null,
			'fs_subscription_id' => (int) $sub->id,
			'fs_license_id'      => ! empty( $sub->license_id ) ? (int) $sub->license_id : null,
			'fs_plan_id'         => ! empty( $sub->plan_id ) ? (int) $sub->plan_id : null,
			'fs_pricing_id'      => ! empty( $sub->pricing_id ) ? (int) $sub->pricing_id : null,
			'billing_cycle'      => absint( $sub->billing_cycle ?? 0 ),
			'plan_name'          => $pricing ? $pricing->plan_title : (string) ( $sub->plan_name ?? '' ),
			'licenses'           => $pricing ? $pricing->licenses : null,
			'email'              => sanitize_email( (string) ( $sub->email ?? ( $user->email ?? '' ) ) ),
			'first_name'         => (string) ( $user->first_name ?? ( $sub->first ?? '' ) ),
			'last_name'          => (string) ( $user->last_name ?? ( $sub->last ?? '' ) ),
			'marketing_allowed'  => $user ? $user->marketing_allowed : null,
			'gateway'            => (string) ( $sub->gateway ?? '' ),
			'amount'             => (float) ( $sub->renewal_amount ?? $sub->amount_per_cycle ?? 0 ),
			'currency'           => strtoupper( (string) ( $sub->currency ?? 'usd' ) ),
			'failed_payments'    => absint( $sub->failed_payments ?? 0 ),
			'started_at'         => self::dt( $sub->created ?? null ),
			'next_payment'       => self::dt( $sub->next_payment ?? null ),
			'trial_ends'         => self::dt( $sub->trial_ends ?? null ),
			'canceled_at'        => self::dt( $sub->canceled_at ?? null ),
			'raw'                => wp_json_encode( $sub ),
		];

		$existing = self::find_by( 'fs_subscription_id', (int) $sub->id );

		return self::save_row( $existing, $row );
	}

	/**
	 * Attach a Freemius license to its subscription rows, or store it as a
	 * license-only record when no subscription owns it.
	 */
	public static function upsert_license( int $fs_product_id, object $lic ): void {
		global $wpdb;
		$table = Database::records_table();

		$license_fields = [
			'fs_license_id'      => (int) $lic->id,
			'license_expiration' => self::dt( $lic->expiration ?? null ),
			'license_quota'      => isset( $lic->quota ) ? (int) $lic->quota : null,
			'license_activated'  => isset( $lic->activated ) ? (int) $lic->activated : null,
			'license_cancelled'  => ! empty( $lic->is_cancelled ) ? 1 : 0,
			'license_key'        => ! empty( $lic->secret_key ) ? (string) $lic->secret_key : null,
		];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$where_sub = ! empty( $lic->subscription_id ) ? $wpdb->prepare( ' OR fs_subscription_id = %d', (int) $lic->subscription_id ) : '';
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE fs_license_id = %d{$where_sub}", (int) $lic->id ) );
		// phpcs:enable

		if ( $rows ) {
			foreach ( $rows as $row ) {
				self::save_row( $row, $license_fields );
			}
			self::mark_replaced( (int) $lic->id, ! empty( $lic->subscription_id ) ? (int) $lic->subscription_id : 0 );

			return;
		}

		$user    = ! empty( $lic->user_id ) ? self::get_user( (int) $lic->user_id ) : null;
		$pricing = ! empty( $lic->pricing_id ) ? self::get_pricing( (int) $lic->pricing_id ) : null;
		// No pricing (bundle's per-product license): key it by plan.
		$pricing_key = ! empty( $lic->pricing_id ) ? (int) $lic->pricing_id : ( ! empty( $lic->plan_id ) ? self::plan_key( (int) $lic->plan_id ) : null );

		self::save_row( null, array_merge( $license_fields, [
			'fs_product_id'     => $fs_product_id,
			'fs_user_id'        => ! empty( $lic->user_id ) ? (int) $lic->user_id : null,
			'fs_plan_id'        => ! empty( $lic->plan_id ) ? (int) $lic->plan_id : null,
			'fs_pricing_id'     => $pricing_key,
			// License-only: lifetime when it never expires, otherwise annual.
			'billing_cycle'     => empty( $lic->expiration ) ? 0 : 12,
			'plan_name'         => $pricing ? $pricing->plan_title : ( ! empty( $lic->plan_id ) ? self::plan_title( (int) $lic->plan_id ) : '' ),
			'licenses'          => $pricing ? $pricing->licenses : null,
			'email'             => $user ? $user->email : '',
			'first_name'        => $user ? $user->first_name : '',
			'last_name'         => $user ? $user->last_name : '',
			'marketing_allowed' => $user ? $user->marketing_allowed : null,
			'amount'            => $pricing ? (float) ( empty( $lic->expiration ) ? $pricing->lifetime_price : $pricing->annual_price ) : null,
			'currency'          => $pricing ? $pricing->currency : null,
			'started_at'        => self::dt( $lic->created ?? null ),
			'raw'               => wp_json_encode( $lic ),
		] ) );
	}

	/**
	 * When one license has several subscriptions (cancelled, then bought
	 * again), keep only the current one in campaigns: older *cancelled* ones
	 * become `replaced`.
	 */
	private static function mark_replaced( int $fs_license_id, int $current_sub_id ): void {
		global $wpdb;
		$table = Database::records_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $current_sub_id ) {
			$current_sub_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(fs_subscription_id) FROM {$table} WHERE fs_license_id = %d", $fs_license_id ) );
		}

		if ( ! $current_sub_id ) {
			return;
		}

		$wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET status = 'replaced' WHERE fs_license_id = %d AND fs_subscription_id IS NOT NULL AND fs_subscription_id <> %d AND canceled_at IS NOT NULL",
			$fs_license_id,
			$current_sub_id
		) );
		// phpcs:enable
	}

	private static function save_row( ?object $existing, array $data ): int {
		global $wpdb;
		$table = Database::records_table();

		$merged = array_merge( $existing ? (array) $existing : [], $data );
		// `replaced` sticks while the old subscription is still cancelled.
		if ( ! $existing || 'replaced' !== $existing->status || empty( $merged['canceled_at'] ) ) {
			$data['status'] = self::derive_status( (object) $merged );
		}

		$data['updated_at']     = self::now();
		$data['last_synced_at'] = self::now();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $existing ) {
			$wpdb->update( $table, $data, [ 'id' => (int) $existing->id ] );
			$id = (int) $existing->id;
		} else {
			$data['created_at'] = self::now();
			$wpdb->insert( $table, $data );
			$id = (int) $wpdb->insert_id;
		}
		// phpcs:enable

		if ( $id ) {
			self::apply_mapping_to( $id );
		}

		return $id;
	}

	public static function derive_status( object $r ): string {
		$now = time();

		if ( ! empty( $r->fs_subscription_id ) ) {
			if ( ! empty( $r->canceled_at ) ) {
				return 'cancelled';
			}
			if ( ! empty( $r->trial_ends ) && self::ts( $r->trial_ends ) > $now ) {
				return 'trial';
			}
			if ( ! empty( $r->license_expiration ) && self::ts( $r->license_expiration ) < $now ) {
				return 'expired';
			}
			if ( (int) ( $r->failed_payments ?? 0 ) > 0 ) {
				return 'past_due';
			}

			return 'active';
		}

		if ( ! empty( $r->license_cancelled ) ) {
			return 'cancelled';
		}
		if ( empty( $r->license_expiration ) ) {
			return 'lifetime';
		}

		return self::ts( $r->license_expiration ) < $now ? 'expired' : 'non_renewing';
	}

	/** Copy the saved mapping (product + price) onto one record. */
	public static function apply_mapping_to( int $id ): void {
		global $wpdb;
		$records = Database::records_table();
		$map     = Database::map_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$records} r LEFT JOIN {$map} m ON m.fs_pricing_id = r.fs_pricing_id AND m.billing_cycle = r.billing_cycle SET r.product_id = m.product_id, r.price_id = m.price_id WHERE r.id = %d", $id ) );
	}

	/* ------------------------------------------------------------------
	 * Listing
	 * ------------------------------------------------------------------ */

	/**
	 * Build the WHERE clause for the list table / export / bulk actions.
	 */
	public static function where( array $f ): string {
		global $wpdb;
		$w = [ '1=1' ];

		$statuses = array_values( array_intersect( (array) ( $f['status'] ?? [] ), self::STATUSES ) );
		if ( $statuses ) {
			$w[] = "r.status IN ('" . implode( "','", array_map( 'esc_sql', $statuses ) ) . "')";
		}
		if ( ! empty( $f['fs_plan_id'] ) ) {
			$w[] = $wpdb->prepare( 'r.fs_plan_id = %d', (int) $f['fs_plan_id'] );
		}
		if ( isset( $f['billing_cycle'] ) && '' !== $f['billing_cycle'] && null !== $f['billing_cycle'] ) {
			$w[] = $wpdb->prepare( 'r.billing_cycle = %d', (int) $f['billing_cycle'] );
		}
		if ( ! empty( $f['billing'] ) ) {
			$w[] = $wpdb->prepare( 'r.billing = %s', (string) $f['billing'] );
		}
		if ( ! empty( $f['apply_state'] ) && in_array( $f['apply_state'], self::APPLY_STATES, true ) ) {
			$w[] = $wpdb->prepare( 'r.apply_state = %s', (string) $f['apply_state'] );
		}
		if ( 'yes' === ( $f['mapped'] ?? '' ) ) {
			$w[] = 'r.price_id IS NOT NULL';
		} elseif ( 'no' === ( $f['mapped'] ?? '' ) ) {
			$w[] = 'r.price_id IS NULL';
		}
		if ( ! empty( $f['key_reissued'] ) ) {
			$w[] = 'r.key_reissued = 1';
		}
		if ( ! empty( $f['review'] ) && in_array( $f['review'], [ 'new', 'exists', 'linked' ], true ) ) {
			$w[] = $wpdb->prepare( 'r.review = %s', (string) $f['review'] );
		}
		if ( ! empty( $f['fs_product_id'] ) ) {
			$w[] = $wpdb->prepare( 'r.fs_product_id = %d', (int) $f['fs_product_id'] );
		}
		if ( ! empty( $f['ids'] ) && is_array( $f['ids'] ) ) {
			$w[] = 'r.id IN (' . implode( ',', array_map( 'absint', $f['ids'] ) ) . ')';
		}
		if ( ! empty( $f['search'] ) ) {
			$like = '%' . $wpdb->esc_like( (string) $f['search'] ) . '%';
			$w[]  = $wpdb->prepare( '(r.email LIKE %s OR r.first_name LIKE %s OR r.last_name LIKE %s OR r.fs_subscription_id = %d OR r.fs_license_id = %d)', $like, $like, $like, (int) $f['search'], (int) $f['search'] );
		}

		return implode( ' AND ', $w );
	}

	public static function query( array $f, int $page = 1, int $per_page = 20 ): array {
		global $wpdb;
		$table  = Database::records_table();
		$where  = self::where( $f );
		$offset = max( 0, ( $page - 1 ) * $per_page );

		$orderby = in_array( $f['orderby'] ?? '', [ 'id', 'email', 'status', 'next_payment', 'canceled_at', 'license_expiration', 'amount', 'started_at' ], true ) ? $f['orderby'] : 'id';
		$order   = 'asc' === strtolower( (string) ( $f['order'] ?? '' ) ) ? 'ASC' : 'DESC';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} r WHERE {$where}" );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT r.* FROM {$table} r WHERE {$where} ORDER BY r.{$orderby} {$order}, r.id DESC LIMIT %d OFFSET %d",
			$per_page,
			$offset
		) );
		// phpcs:enable

		return [
			'items' => array_map( [ __CLASS__, 'to_public' ], $rows ?: [] ),
			'total' => $total,
		];
	}

	/** @return int[] Ids matching the filters (for bulk actions). */
	public static function ids( array $f, int $limit = 0 ): array {
		global $wpdb;
		$table = Database::records_table();
		$where = self::where( $f );
		$sql   = "SELECT r.id FROM {$table} r WHERE {$where} ORDER BY r.id ASC" . ( $limit ? ' LIMIT ' . absint( $limit ) : '' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
	}

	/** Counts per status, honouring every filter except status itself. */
	public static function status_counts( array $f ): array {
		global $wpdb;
		$table = Database::records_table();
		unset( $f['status'] );
		$where = self::where( $f );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows   = $wpdb->get_results( "SELECT r.status, COUNT(*) AS c FROM {$table} r WHERE {$where} GROUP BY r.status" );
		$counts = array_fill_keys( self::STATUSES, 0 );
		$all    = 0;
		foreach ( (array) $rows as $row ) {
			$counts[ $row->status ] = (int) $row->c;
			$all                   += (int) $row->c;
		}
		$counts['all'] = $all;

		return $counts;
	}

	/** Plans seen in the records, for the filter dropdown. */
	public static function plan_options(): array {
		global $wpdb;
		$table = Database::records_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT fs_plan_id, MAX(plan_name) AS plan_name FROM {$table} WHERE fs_plan_id IS NOT NULL GROUP BY fs_plan_id ORDER BY plan_name" );

		return array_map( static fn( $r ) => [
			'value' => (int) $r->fs_plan_id,
			'label' => $r->plan_name ? $r->plan_name : '#' . $r->fs_plan_id,
		], (array) $rows );
	}

	public static function to_public( object $r ): array {
		$out = (array) $r;
		unset( $out['raw'], $out['license_key'] );

		foreach ( [ 'id', 'fs_product_id', 'fs_user_id', 'fs_subscription_id', 'fs_license_id', 'fs_plan_id', 'fs_pricing_id', 'billing_cycle', 'licenses', 'failed_payments', 'license_quota', 'license_activated', 'user_id', 'product_id', 'price_id', 'se_subscription_id', 'se_license_id' ] as $k ) {
			$out[ $k ] = null === $out[ $k ] ? null : (int) $out[ $k ];
		}
		$out['amount']            = null === $out['amount'] ? null : (float) $out['amount'];
		$out['license_cancelled'] = (bool) $out['license_cancelled'];
		$out['key_reissued']      = ! empty( $out['key_reissued'] );
		$out['bundled_license']   = self::is_plan_key( $out['fs_pricing_id'] );
		$out['marketing_allowed'] = null === $out['marketing_allowed'] ? null : (bool) $out['marketing_allowed'];

		return $out;
	}
}
