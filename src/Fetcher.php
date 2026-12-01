<?php

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background fetch of every configured Freemius product into the staging
 * tables. Runs as a chain of Action Scheduler actions so large stores never
 * hit a PHP timeout; the admin page polls `state()` for progress.
 *
 * Stages per product: plans (+ pricing) → users → subscriptions → licenses
 * → payments → refunds.
 * Every write is an upsert keyed by the Freemius id, so a re-run refreshes.
 */
final class Fetcher {

	const HOOK   = 'storeengine_freemius_connector/fetch_step';
	const GROUP  = 'storeengine-freemius-connector';
	const OPTION = 'storeengine_freemius_connector_fetch';
	const STAGES = [ 'plans', 'users', 'subscriptions', 'licenses', 'payments', 'refunds' ];

	/** Pages handled per action before handing over to the next one. */
	const PAGES_PER_STEP = 4;

	public static function init(): void {
		add_action( self::HOOK, [ __CLASS__, 'step' ] );
	}

	public static function state(): array {
		$state = get_option( self::OPTION, [] );

		return array_merge( [
			'running'       => false,
			'started_at'    => null,
			'finished_at'   => null,
			'product_index' => 0,
			'stage'         => 'plans',
			'offset'        => 0,
			'counts'        => array_fill_keys( self::STAGES, 0 ),
			'error'         => null,
		], is_array( $state ) ? $state : [] );
	}

	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	public static function start(): array {
		if ( ! Settings::is_connected() ) {
			return [ 'error' => __( 'Add your Freemius product ID and API token first.', 'storeengine-freemius-connector' ) ];
		}

		self::cancel();
		Reviewer::invalidate();

		$state = [
			'running'       => true,
			'started_at'    => Records::now(),
			'finished_at'   => null,
			'product_index' => 0,
			'stage'         => 'plans',
			'offset'        => 0,
			'counts'        => array_fill_keys( self::STAGES, 0 ),
			'error'         => null,
		];
		self::save( $state );
		self::enqueue();

		return self::state();
	}

	public static function cancel(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}

		$state = self::state();
		if ( $state['running'] ) {
			$state['running'] = false;
			self::save( $state );
		}
	}

	private static function enqueue(): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			Jobs::enqueue( self::HOOK );
		}
	}

	/** One chunk; skipped when another request is already running one. */
	public static function step(): void {
		Jobs::with_lock( 'fetch', [ __CLASS__, 'run_step' ] );
	}

	public static function run_step(): void {
		$state = self::state();
		if ( ! $state['running'] ) {
			return;
		}

		$products = Settings::product_ids();
		$client   = new FreemiusClient();

		try {
			for ( $i = 0; $i < self::PAGES_PER_STEP; $i++ ) {
				if ( ! isset( $products[ $state['product_index'] ] ) ) {
					$state['running']     = false;
					$state['finished_at'] = Records::now();
					self::save( $state );

					do_action( 'storeengine_freemius_connector/fetch_finished', $state );

					return;
				}

				$product_id = (int) $products[ $state['product_index'] ];
				$done       = self::run_stage( $client, $product_id, $state );

				if ( is_wp_error( $done ) ) {
					$state['running'] = false;
					$state['error']   = $done->get_error_message();
					self::save( $state );

					return;
				}

				if ( $done ) {
					$next = array_search( $state['stage'], self::STAGES, true ) + 1;
					if ( isset( self::STAGES[ $next ] ) ) {
						$state['stage'] = self::STAGES[ $next ];
					} else {
						$state['stage'] = self::STAGES[0];
						++$state['product_index'];
					}
					$state['offset'] = 0;
				}

				self::save( $state );
			}
		} catch ( \Throwable $e ) {
			$state['running'] = false;
			$state['error']   = $e->getMessage();
			self::save( $state );

			return;
		}

		self::enqueue();
	}

	/**
	 * Process one page of the current stage.
	 *
	 * @return bool|\WP_Error True when the stage is complete.
	 */
	private static function run_stage( FreemiusClient $client, int $product_id, array &$state ) {
		if ( 'plans' === $state['stage'] ) {
			$plans = $client->page( $product_id, 'plans', 0 );
			if ( is_wp_error( $plans ) ) {
				return $plans;
			}

			foreach ( $plans as $plan ) {
				$pricing = $client->get( $product_id, "plans/{$plan->id}/pricing.json" );
				if ( is_wp_error( $pricing ) ) {
					return $pricing;
				}
				foreach ( (array) ( $pricing->pricing ?? [] ) as $price ) {
					Records::upsert_pricing( $product_id, $plan, $price );
					$state['counts']['plans'] = ( $state['counts']['plans'] ?? 0 ) + 1;
				}
			}

			return true;
		}

		$resource = 'refunds' === $state['stage'] ? 'payments' : $state['stage'];
		$query    = [];
		if ( in_array( $state['stage'], [ 'subscriptions', 'payments', 'refunds' ], true ) ) {
			$query['extended'] = 'true';
		}
		if ( 'refunds' === $state['stage'] ) {
			$query['filter'] = 'refunds';
		}
		$items = $client->page( $product_id, $resource, (int) $state['offset'], $query );
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		foreach ( $items as $item ) {
			switch ( $state['stage'] ) {
				case 'users':
					Records::upsert_user( $product_id, $item );
					break;
				case 'subscriptions':
					Records::upsert_subscription( $product_id, $item );
					break;
				case 'licenses':
					Records::upsert_license( $product_id, $item );
					break;
				case 'payments':
				case 'refunds':
					Payments::upsert( $product_id, $item );
					break;
			}
			$state['counts'][ $state['stage'] ] = ( $state['counts'][ $state['stage'] ] ?? 0 ) + 1;
		}

		$state['offset'] += FreemiusClient::PAGE_SIZE;

		return count( $items ) < FreemiusClient::PAGE_SIZE;
	}
}
