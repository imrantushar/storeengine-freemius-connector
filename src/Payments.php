<?php

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Staged Freemius payments and refunds (order history).
 *
 * A payment's package (pricing × billing cycle) maps to a StoreEngine price
 * through the same map table as records, so it imports as an order for that
 * price.
 */
final class Payments {

	public static function get( int $id ): ?object {
		global $wpdb;
		$table = Database::payments_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );

		return $row ?: null;
	}

	public static function find( int $fs_payment_id ): ?object {
		global $wpdb;
		$table = Database::payments_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE fs_payment_id = %d", $fs_payment_id ) );

		return $row ?: null;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( Database::payments_table(), $data, [ 'id' => $id ] );
	}

	/**
	 * Insert or refresh a staged payment / refund from the Freemius API
	 * (`payments.json?extended=true`).
	 */
	public static function upsert( int $fs_product_id, object $p ): int {
		global $wpdb;
		$table = Database::payments_table();

		$type = (string) ( $p->type ?? 'payment' );
		$type = 'refund' === $type || (float) ( $p->gross ?? 0 ) < 0 ? 'refund' : 'payment';

		$sub_id = ! empty( $p->subscription_id ) ? (int) $p->subscription_id : null;
		$cycle  = isset( $p->billing_cycle ) ? absint( $p->billing_cycle ) : null;

		// Payments rarely carry the cycle: take it from the purchase record.
		if ( null === $cycle ) {
			$record = $sub_id ? Records::find_by( 'fs_subscription_id', $sub_id ) : null;
			if ( ! $record && ! empty( $p->license_id ) ) {
				$record = Records::find_by( 'fs_license_id', (int) $p->license_id );
			}
			$cycle = $record ? (int) $record->billing_cycle : 0;
		}

		$email = (string) ( $p->email ?? '' );
		if ( '' === $email && ! empty( $p->user_id ) ) {
			$user  = Records::get_user( (int) $p->user_id );
			$email = $user ? (string) $user->email : '';
		}

		$row = [
			'fs_product_id'      => $fs_product_id,
			'fs_payment_id'      => (int) $p->id,
			'type'               => $type,
			'bound_payment_id'   => ! empty( $p->bound_payment_id ) ? (int) $p->bound_payment_id : null,
			'fs_user_id'         => ! empty( $p->user_id ) ? (int) $p->user_id : null,
			'fs_subscription_id' => $sub_id,
			'fs_license_id'      => ! empty( $p->license_id ) ? (int) $p->license_id : null,
			'fs_plan_id'         => ! empty( $p->plan_id ) ? (int) $p->plan_id : null,
			'fs_pricing_id'      => ! empty( $p->pricing_id ) ? (int) $p->pricing_id : null,
			'billing_cycle'      => $cycle,
			'is_renewal'         => ! empty( $p->is_renewal ) ? 1 : 0,
			'gross'              => abs( (float) ( $p->gross ?? 0 ) ),
			'vat'                => abs( (float) ( $p->vat ?? 0 ) ),
			'vat_id'             => ! empty( $p->vat_id ) ? (string) $p->vat_id : null,
			'gateway'            => (string) ( $p->gateway ?? '' ),
			'gateway_fee'        => abs( (float) ( $p->gateway_fee ?? 0 ) ),
			'currency'           => strtoupper( (string) ( $p->currency ?? 'usd' ) ),
			'email'              => sanitize_email( $email ),
			'country_code'       => ! empty( $p->country_code ) ? strtoupper( substr( (string) $p->country_code, 0, 4 ) ) : null,
			'external_id'        => ! empty( $p->external_id ) ? (string) $p->external_id : null,
			'coupon_id'          => ! empty( $p->coupon_id ) ? (int) $p->coupon_id : null,
			'source'             => ! empty( $p->source ) ? (string) $p->source : null,
			'refund_reason'      => ! empty( $p->refund_reason ) ? (string) $p->refund_reason : null,
			'created'            => Records::dt( $p->created ?? null ),
			'raw'                => wp_json_encode( $p ),
		];

		$existing = self::find( (int) $p->id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $existing ) {
			$wpdb->update( $table, $row, [ 'id' => (int) $existing->id ] );
			$id = (int) $existing->id;
		} else {
			$wpdb->insert( $table, $row );
			$id = (int) $wpdb->insert_id;
		}
		// phpcs:enable

		if ( $id ) {
			self::apply_mapping_to( $id );
		}

		return $id;
	}

	public static function apply_mapping_to( int $id ): void {
		global $wpdb;
		$payments = Database::payments_table();
		$map      = Database::map_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$payments} p LEFT JOIN {$map} m ON m.fs_pricing_id = p.fs_pricing_id AND m.billing_cycle = p.billing_cycle SET p.product_id = m.product_id, p.price_id = m.price_id WHERE p.id = %d", $id ) );
	}

	/** Re-apply the whole map (after the admin saves mappings). */
	public static function apply_mapping_all(): void {
		global $wpdb;
		$payments = Database::payments_table();
		$map      = Database::map_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE {$payments} p LEFT JOIN {$map} m ON m.fs_pricing_id = p.fs_pricing_id AND m.billing_cycle = p.billing_cycle SET p.product_id = m.product_id, p.price_id = m.price_id" );
	}

	/** Paged list for the review drill-down. */
	public static function query( array $f, int $page = 1, int $per_page = 20 ): array {
		global $wpdb;
		$table = Database::payments_table();
		$w     = [ '1=1' ];

		if ( ! empty( $f['type'] ) ) {
			$w[] = $wpdb->prepare( 'type = %s', (string) $f['type'] );
		}
		if ( ! empty( $f['review'] ) ) {
			$w[] = $wpdb->prepare( 'review = %s', (string) $f['review'] );
		}
		if ( ! empty( $f['search'] ) ) {
			$w[] = $wpdb->prepare( '(email LIKE %s OR fs_payment_id = %d)', '%' . $wpdb->esc_like( (string) $f['search'] ) . '%', (int) $f['search'] );
		}
		$where  = implode( ' AND ', $w );
		$offset = max( 0, ( $page - 1 ) * $per_page );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY created DESC, id DESC LIMIT %d OFFSET %d", $per_page, $offset ) );
		// phpcs:enable

		return [
			'items' => array_map( static function ( $r ) {
				$out = (array) $r;
				unset( $out['raw'] );
				foreach ( [ 'id', 'fs_payment_id', 'bound_payment_id', 'fs_user_id', 'fs_subscription_id', 'fs_license_id', 'fs_plan_id', 'fs_pricing_id', 'billing_cycle', 'price_id', 'product_id', 'se_order_id' ] as $k ) {
					$out[ $k ] = null === $out[ $k ] ? null : (int) $out[ $k ];
				}
				foreach ( [ 'gross', 'vat', 'gateway_fee' ] as $k ) {
					$out[ $k ] = (float) $out[ $k ];
				}
				$out['is_renewal'] = (bool) $out['is_renewal'];

				return $out;
			}, $rows ?: [] ),
			'total' => $total,
		];
	}
}
