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
			ORDER BY plan_name, licenses, r.billing_cycle
		" );
		// phpcs:enable

		$out = [];
		foreach ( (array) $rows as $row ) {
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
				'licenses'      => null === $row->licenses ? null : (int) $row->licenses,
				'fs_amount'     => null === $amount ? null : (float) $amount,
				'currency'      => (string) $row->currency,
				'total'         => (int) $row->total,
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
	 * Suggest a price on `$product_id` for each map row of a Freemius plan
	 * (or for the given rows). Scoring: billing interval must match; then
	 * same activation limit and same amount win.
	 *
	 * @return array [{key, product_id, price_id, price_name, score}]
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

			foreach ( $prices as $price ) {
				$score = self::score( $row, $price );
				if ( $score > $best_score ) {
					$best_score = $score;
					$best       = $price;
				}
			}

			if ( $best && $best_score >= 0 ) {
				$out[] = [
					'key'        => $row['key'],
					'product_id' => $product_id,
					'price_id'   => $best->get_id(),
					'price_name' => self::price_label( $best ),
					'score'      => $best_score,
				];
			}
		}

		return $out;
	}

	/** -1 = incompatible billing interval. */
	private static function score( array $row, Price $price ): int {
		$cycle = (int) $row['billing_cycle'];

		if ( 0 === $cycle ) {
			if ( 'subscription' === $price->get_type() ) {
				return -1;
			}
		} else {
			if ( 'subscription' !== $price->get_type() ) {
				return -1;
			}
			$months = 'year' === $price->get_payment_duration_type() ? 12 * $price->get_payment_duration() : ( 'month' === $price->get_payment_duration_type() ? $price->get_payment_duration() : 0 );
			if ( $months !== $cycle ) {
				return -1;
			}
		}

		$score = 1;

		$limit    = $price->get_enable_license_activation_limit() ? $price->get_license_activation_limit() : 0;
		$licenses = (int) ( $row['licenses'] ?? 0 );
		if ( $limit === $licenses ) {
			$score += 4;
		}

		if ( null !== $row['fs_amount'] && abs( (float) $row['fs_amount'] - $price->get_price() ) < 0.01 ) {
			$score += 2;
		}

		return $score;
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
