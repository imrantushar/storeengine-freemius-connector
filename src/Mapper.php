<?php

namespace StoreEngineFreemiusConnector;

use StoreEngine\Classes\Price;
use StoreEngine\Utils\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Freemius pricing × billing cycle → StoreEngine product + price.
 *
 * The map list is built from what customers actually bought (records), so
 * every row that needs a decision shows up — even a pricing Freemius has
 * since deleted from the plan.
 */
final class Mapper {

	public static function rows(): array {
		global $wpdb;
		$records = Database::records_table();
		$plans   = Database::plans_table();
		$map     = Database::map_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "
			SELECT
				r.fs_product_id, r.fs_plan_id, r.fs_pricing_id, r.billing_cycle,
				MAX(r.plan_name) AS plan_name,
				MAX(r.currency) AS currency,
				COUNT(*) AS total,
				SUM(r.status IN ('active','trial','past_due','lifetime','non_renewing')) AS live,
				SUM(r.status = 'cancelled') AS cancelled,
				SUM(r.status = 'expired') AS expired,
				MAX(p.licenses) AS licenses,
				MAX(p.id) AS has_pricing,
				MAX(r.license_quota) AS license_quota,
				SUM(r.license_quota IS NULL AND r.fs_license_id IS NOT NULL) AS unlimited_licenses,
				MAX(p.monthly_price) AS monthly_price,
				MAX(p.annual_price) AS annual_price,
				MAX(p.lifetime_price) AS lifetime_price,
				MAX(m.product_id) AS product_id,
				MAX(m.price_id) AS price_id
			FROM {$records} r
			LEFT JOIN {$plans} p ON p.fs_pricing_id = r.fs_pricing_id
			LEFT JOIN {$map} m ON m.fs_pricing_id = r.fs_pricing_id AND m.billing_cycle = r.billing_cycle
			WHERE r.fs_pricing_id IS NOT NULL AND r.status <> 'replaced'
			GROUP BY r.fs_product_id, r.fs_plan_id, r.fs_pricing_id, r.billing_cycle
			ORDER BY r.fs_product_id, plan_name, licenses, r.billing_cycle
		" );

		// Packages that only appear in payment history (e.g. a license later
		// upgraded to another plan) must be mappable too, or those payments
		// can never be imported.
		$payments = Database::payments_table();
		$pay      = $wpdb->get_results( "SELECT fs_product_id, fs_plan_id, fs_pricing_id, billing_cycle, COUNT(*) AS n, MAX(currency) AS currency
			FROM {$payments} WHERE type = 'payment' AND fs_pricing_id IS NOT NULL
			GROUP BY fs_product_id, fs_plan_id, fs_pricing_id, billing_cycle" );
		$index = [];
		foreach ( (array) $rows as $i => $row ) {
			$index[ $row->fs_pricing_id . ':' . $row->billing_cycle ] = $i;
		}
		foreach ( (array) $pay as $pc ) {
			$key = $pc->fs_pricing_id . ':' . $pc->billing_cycle;
			if ( isset( $index[ $key ] ) ) {
				$rows[ $index[ $key ] ]->payments = (int) $pc->n;
				continue;
			}
			$pricing = Records::get_pricing( (int) $pc->fs_pricing_id );
			$mapped  = $wpdb->get_row( $wpdb->prepare( "SELECT product_id, price_id FROM {$map} WHERE fs_pricing_id = %d AND billing_cycle = %d", $pc->fs_pricing_id, $pc->billing_cycle ) );
			$rows[]  = (object) [
				'fs_product_id'      => $pc->fs_product_id,
				'fs_plan_id'         => $pc->fs_plan_id,
				'fs_pricing_id'      => $pc->fs_pricing_id,
				'billing_cycle'      => $pc->billing_cycle,
				'plan_name'          => $pricing ? $pricing->plan_title : (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(plan_name) FROM {$records} WHERE fs_plan_id = %d", $pc->fs_plan_id ) ),
				'currency'           => $pc->currency,
				'total'              => 0,
				'live'               => 0,
				'cancelled'          => 0,
				'expired'            => 0,
				'licenses'           => $pricing ? $pricing->licenses : null,
				'has_pricing'        => $pricing ? 1 : null,
				'license_quota'      => null,
				'unlimited_licenses' => 0,
				'monthly_price'      => $pricing ? $pricing->monthly_price : null,
				'annual_price'       => $pricing ? $pricing->annual_price : null,
				'lifetime_price'     => $pricing ? $pricing->lifetime_price : null,
				'product_id'         => $mapped ? $mapped->product_id : null,
				'price_id'           => $mapped ? $mapped->price_id : null,
				'payments'           => (int) $pc->n,
				'payments_only'      => true,
			];
		}
		usort( $rows, static fn( $a, $b ) => [ (int) $a->fs_product_id, (string) $a->plan_name, (int) $a->licenses, (int) $a->billing_cycle ] <=> [ (int) $b->fs_product_id, (string) $b->plan_name, (int) $b->licenses, (int) $b->billing_cycle ] );
		// phpcs:enable

		$titles = [];
		foreach ( (array) Settings::get_value( 'products' ) as $product ) {
			$titles[ (int) ( $product['id'] ?? 0 ) ] = (string) ( $product['title'] ?? '' );
		}

		$out = [];
		foreach ( (array) $rows as $row ) {
			// Plan or pricing deleted in Freemius: take the site limit from the
			// customers' licenses (null quota = unlimited).
			$licenses = $row->has_pricing
				? ( null === $row->licenses ? null : (int) $row->licenses )
				: ( (int) $row->unlimited_licenses > 0 || null === $row->license_quota ? null : (int) $row->license_quota );

			$cycle  = (int) $row->billing_cycle;
			$amount = 1 === $cycle ? $row->monthly_price : ( 12 === $cycle ? $row->annual_price : $row->lifetime_price );

			$product_name = '';
			$price_name   = '';
			if ( $row->product_id ) {
				$product      = Helper::get_product( (int) $row->product_id );
				$product_name = $product ? $product->get_name() : '';
			}
			if ( $row->price_id ) {
				$price      = new Price( (int) $row->price_id );
				$price_name = $price->get_id() ? self::price_label( $price ) : '';
			}

			$out[] = [
				'key'           => $row->fs_pricing_id . ':' . $cycle,
				'fs_product_id' => (int) $row->fs_product_id,
				'fs_plan_id'    => (int) $row->fs_plan_id,
				'fs_pricing_id' => (int) $row->fs_pricing_id,
				'billing_cycle' => $cycle,
				'plan_name'     => (string) $row->plan_name,
				// No Freemius pricing at all (a bundle's per-product license) vs. a deleted pricing.
				'plan_only'     => Records::is_plan_key( $row->fs_pricing_id ),
				'plan_deleted'  => ! $row->has_pricing && ! Records::is_plan_key( $row->fs_pricing_id ),
				'product_title' => $titles[ (int) $row->fs_product_id ] ?? '',
				'licenses'      => $licenses,
				'fs_amount'     => null === $amount ? null : (float) $amount,
				'currency'      => (string) $row->currency,
				'total'         => (int) $row->total,
				'payments'      => (int) ( $row->payments ?? 0 ),
				'payments_only' => ! empty( $row->payments_only ),
				'live'          => (int) $row->live,
				'cancelled'     => (int) $row->cancelled,
				'expired'       => (int) $row->expired,
				'product_id'    => $row->product_id ? (int) $row->product_id : null,
				'price_id'      => $row->price_id ? (int) $row->price_id : null,
				'product_name'  => $product_name,
				'price_name'    => $price_name,
			];
		}

		return $out;
	}

	/**
	 * Save mappings and push product/price onto every matching record.
	 *
	 * @param array $items [{fs_pricing_id, billing_cycle, fs_plan_id, fs_product_id, product_id, price_id}]
	 */
	public static function save( array $items ): int {
		global $wpdb;
		$map     = Database::map_table();
		$records = Database::records_table();
		$saved   = 0;

		foreach ( $items as $item ) {
			$pricing_id = absint( $item['fs_pricing_id'] ?? 0 );
			$cycle      = absint( $item['billing_cycle'] ?? 0 );
			if ( ! $pricing_id ) {
				continue;
			}

			$product_id = absint( $item['product_id'] ?? 0 ) ?: null;
			$price_id   = absint( $item['price_id'] ?? 0 ) ?: null;

			// A price must belong to the chosen product.
			if ( $price_id ) {
				$price = new Price( $price_id );
				if ( ! $price->get_id() || ( $product_id && $price->get_product_id() !== $product_id ) ) {
					continue;
				}
				$product_id = $price->get_product_id();
			}

			// Ints are cast, so NULL can go in literally (prepare() would turn it into '').
			$product_sql = $product_id ? (string) (int) $product_id : 'NULL';
			$price_sql   = $price_id ? (string) (int) $price_id : 'NULL';

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$map} (fs_product_id, fs_plan_id, fs_pricing_id, billing_cycle, product_id, price_id, updated_at)
				VALUES (%d, %d, %d, %d, {$product_sql}, {$price_sql}, %s)
				ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), price_id = VALUES(price_id), updated_at = VALUES(updated_at)",
				absint( $item['fs_product_id'] ?? 0 ),
				absint( $item['fs_plan_id'] ?? 0 ),
				$pricing_id,
				$cycle,
				Records::now()
			) );

			$wpdb->query( $wpdb->prepare(
				"UPDATE {$records} SET product_id = {$product_sql}, price_id = {$price_sql} WHERE fs_pricing_id = %d AND billing_cycle = %d",
				$pricing_id,
				$cycle
			) );
			// phpcs:enable

			++$saved;
		}

		if ( $saved ) {
			Payments::apply_mapping_all();
		}

		return $saved;
	}

	/**
	 * Suggest a price on `$product_id` for each map row of a Freemius plan.
	 *
	 * A price must have the same billing interval. Evidence on top of that:
	 * same site limit (+4), the Freemius plan's name in the price name (+3),
	 * same amount (+2). A suggestion is only "confident" — and only then
	 * filled in automatically — when one price wins outright and it matches
	 * the site limit plus either the amount or the plan name. Otherwise the
	 * admin has to choose: a wrong silent guess would put customers on the
	 * wrong price.
	 *
	 * @return array [{key, product_id, price_id, price_name, score, confident}]
	 */
	public static function suggest( int $product_id, ?int $fs_plan_id = null ): array {
		$product = Helper::get_product( $product_id );
		if ( ! $product ) {
			return [];
		}

		$prices = $product->get_prices();
		$out    = [];

		foreach ( self::rows() as $row ) {
			if ( $fs_plan_id && $row['fs_plan_id'] !== $fs_plan_id ) {
				continue;
			}

			$best       = null;
			$best_score = -1;
			$best_bits  = [];
			$ties       = 0;

			foreach ( $prices as $price ) {
				[ $score, $bits ] = self::score( $row, $price );
				if ( $score > $best_score ) {
					$best_score = $score;
					$best       = $price;
					$best_bits  = $bits;
					$ties       = 0;
				} elseif ( $score === $best_score && $score >= 0 ) {
					++$ties;
				}
			}

			if ( ! $best || $best_score < 0 ) {
				continue;
			}

			$confident = 0 === $ties && ! empty( $best_bits['limit'] ) && ( ! empty( $best_bits['amount'] ) || ! empty( $best_bits['name'] ) );

			$out[] = [
				'key'        => $row['key'],
				'product_id' => $product_id,
				'price_id'   => $best->get_id(),
				'price_name' => self::price_label( $best ),
				'score'      => $best_score,
				'confident'  => $confident,
			];
		}

		return $out;
	}

	private static function normalize( string $text ): string {
		return (string) preg_replace( '/[^a-z0-9]+/', '', strtolower( $text ) );
	}

	/**
	 * @return array{0:int,1:array} Score (-1 = incompatible interval) and which signals matched.
	 */
	private static function score( array $row, Price $price ): array {
		$cycle = (int) $row['billing_cycle'];

		if ( 0 === $cycle ) {
			if ( 'subscription' === $price->get_type() ) {
				return [ -1, [] ];
			}
		} else {
			if ( 'subscription' !== $price->get_type() ) {
				return [ -1, [] ];
			}
			$months = 'year' === $price->get_payment_duration_type() ? 12 * $price->get_payment_duration() : ( 'month' === $price->get_payment_duration_type() ? $price->get_payment_duration() : 0 );
			if ( $months !== $cycle ) {
				return [ -1, [] ];
			}
		}

		$score = 1;
		$bits  = [];

		$limit    = $price->get_enable_license_activation_limit() ? $price->get_license_activation_limit() : 0;
		$licenses = (int) ( $row['licenses'] ?? 0 );
		if ( $limit === $licenses ) {
			$score        += 4;
			$bits['limit'] = true;
		}

		$plan = self::normalize( (string) $row['plan_name'] );
		if ( strlen( $plan ) >= 3 && false !== strpos( self::normalize( $price->get_name() ), $plan ) ) {
			$score       += 3;
			$bits['name'] = true;
		}

		if ( null !== $row['fs_amount'] && abs( (float) $row['fs_amount'] - $price->get_price() ) < 0.01 ) {
			$score         += 2;
			$bits['amount'] = true;
		}

		return [ $score, $bits ];
	}

	public static function price_label( Price $price ): string {
		$label = $price->get_name() ? $price->get_name() : '#' . $price->get_id();

		if ( 'subscription' === $price->get_type() ) {
			$label .= sprintf( ' — %s / %d %s', $price->get_price(), $price->get_payment_duration(), $price->get_payment_duration_type() );
		} else {
			$label .= ' — ' . $price->get_price();
		}

		if ( $price->get_enable_license_activation_limit() ) {
			/* translators: %d: activation limit. */
			$label .= ' · ' . sprintf( _n( '%d site', '%d sites', $price->get_license_activation_limit(), 'storeengine-freemius-connector' ), $price->get_license_activation_limit() );
		}

		return $label;
	}

	/** Prices of a product for the map dropdown. */
	public static function product_prices( int $product_id ): array {
		$product = Helper::get_product( $product_id );
		if ( ! $product ) {
			return [];
		}

		return array_map( static fn( Price $p ) => [
			'value' => $p->get_id(),
			'label' => self::price_label( $p ),
			'type'  => $p->get_type(),
		], $product->get_prices() );
	}
}
