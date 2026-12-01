<?php

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Review step: before anything is imported, compare every staged Freemius
 * item with what the store already has and mark it
 *
 *   new     — not in StoreEngine yet; will be imported if the admin accepts
 *   exists  — already in StoreEngine (e.g. from StoreEngine's old Freemius
 *             import); never created again
 *   linked  — already applied by this connector
 *
 * Matching uses the markers both the old importer and the connector write:
 * users by email or `_freemius_user_id`, subscriptions by
 * `_freemius_subscription_id`, licenses by key, orders/refunds by
 * `_freemius_order_id` (the Freemius payment id).
 *
 * Runs in background chunks (Action Scheduler) so large stores don't time out.
 */
final class Reviewer {

	const HOOK   = 'storeengine_freemius_connector/review_step';
	const OPTION = 'storeengine_freemius_connector_review';
	const PHASES = [ 'users', 'records', 'payments' ];
	const CHUNK  = 200;

	public static function init(): void {
		add_action( self::HOOK, [ __CLASS__, 'step' ] );
	}

	public static function state(): array {
		$state = get_option( self::OPTION, [] );

		return array_merge( [
			'running'     => false,
			'phase'       => 'users',
			'after_id'    => 0,
			'done'        => array_fill_keys( self::PHASES, 0 ),
			'started_at'  => null,
			'finished_at' => null,
			'error'       => null,
		], is_array( $state ) ? $state : [] );
	}

	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	public static function start(): array {
		self::cancel();
		self::save( [
			'running'     => true,
			'phase'       => self::PHASES[0],
			'after_id'    => 0,
			'done'        => array_fill_keys( self::PHASES, 0 ),
			'started_at'  => Records::now(),
			'finished_at' => null,
			'error'       => null,
		] );

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			Jobs::enqueue( self::HOOK );
		}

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

	/** The fetch changed the staged data, so an earlier review no longer holds. */
	public static function invalidate(): void {
		self::cancel();
		delete_option( self::OPTION );
	}

	public static function is_complete(): bool {
		$state = self::state();

		return ! $state['running'] && ! empty( $state['finished_at'] );
	}

	/** One chunk; skipped when another request is already running one. */
	public static function step(): void {
		Jobs::with_lock( 'review', [ __CLASS__, 'run_step' ] );
	}

	public static function run_step(): void {
		$state = self::state();
		if ( ! $state['running'] ) {
			return;
		}

		try {
			$processed = self::run_phase( $state );
		} catch ( \Throwable $e ) {
			$state['running'] = false;
			$state['error']   = $e->getMessage();
			self::save( $state );

			return;
		}

		$state['done'][ $state['phase'] ] = ( $state['done'][ $state['phase'] ] ?? 0 ) + $processed;

		if ( $processed < self::CHUNK ) {
			$next = array_search( $state['phase'], self::PHASES, true ) + 1;
			if ( isset( self::PHASES[ $next ] ) ) {
				$state['phase']    = self::PHASES[ $next ];
				$state['after_id'] = 0;
			} else {
				$state['running']     = false;
				$state['finished_at'] = Records::now();
				self::save( $state );

				return;
			}
		}

		self::save( $state );
		Jobs::enqueue( self::HOOK );
	}

	/** Classify one chunk; returns how many rows it looked at. */
	private static function run_phase( array &$state ): int {
		global $wpdb;
		$after = (int) $state['after_id'];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		switch ( $state['phase'] ) {
			case 'users':
				$table = Database::users_table();
				$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE fs_user_id > %d ORDER BY fs_user_id ASC LIMIT %d", $after, self::CHUNK ) );
				foreach ( $rows as $row ) {
					$user_id = self::user_id_for( (string) $row->email, (int) $row->fs_user_id );
					$wpdb->update( $table, [
						'user_id' => $user_id ? $user_id : null,
						'review'  => $user_id ? 'exists' : 'new',
					], [ 'fs_user_id' => (int) $row->fs_user_id ] );
					$state['after_id'] = (int) $row->fs_user_id;
				}
				break;

			case 'records':
				$table = Database::records_table();
				$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $after, self::CHUNK ) );
				foreach ( $rows as $row ) {
					$wpdb->update( $table, [ 'review' => self::classify_record( $row ) ], [ 'id' => (int) $row->id ] );
					$state['after_id'] = (int) $row->id;
				}
				break;

			case 'payments':
				$table = Database::payments_table();
				$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, fs_payment_id FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $after, self::CHUNK ) );
				foreach ( $rows as $row ) {
					$order_id = self::order_id_for_payment( (int) $row->fs_payment_id );
					$wpdb->update( $table, [
						'review'      => $order_id ? 'exists' : 'new',
						'se_order_id' => $order_id ? $order_id : null,
					], [ 'id' => (int) $row->id ] );
					$state['after_id'] = (int) $row->id;
				}
				break;

			default:
				$rows = [];
		}
		// phpcs:enable

		return count( (array) $rows );
	}

	public static function user_id_for( string $email, int $fs_user_id ): int {
		if ( $email ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				return (int) $user->ID;
			}
		}

		if ( ! $fs_user_id ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_freemius_user_id' AND meta_value = %s LIMIT 1", (string) $fs_user_id ) );
	}

	public static function classify_record( object $row ): string {
		if ( 'applied' === $row->apply_state && ( $row->se_subscription_id || $row->se_license_id ) ) {
			return 'linked';
		}
		if ( $row->fs_subscription_id && Applier::subscription_id_by_fs( (int) $row->fs_subscription_id ) ) {
			return 'exists';
		}
		if ( ! empty( $row->license_key ) && Applier::license_id_by_key( (string) $row->license_key ) ) {
			return 'exists';
		}

		return 'new';
	}

	/** Order or refund already carrying this Freemius payment id (old importer or connector). */
	public static function order_id_for_payment( int $fs_payment_id ): int {
		global $wpdb;

		// Uncached on purpose: Helper::get_order_id_by_meta() caches misses for a day.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT order_id FROM {$wpdb->prefix}storeengine_orders_meta WHERE meta_key = '_freemius_order_id' AND meta_value IN (%s, %s) LIMIT 1",
			(string) $fs_payment_id,
			'fs_' . $fs_payment_id
		) );
	}

	/**
	 * What an import would do, per kind of data.
	 */
	public static function summary(): array {
		global $wpdb;
		$users    = Database::users_table();
		$records  = Database::records_table();
		$payments = Database::payments_table();
		$allowed  = array_map( 'esc_sql', (array) Settings::get_value( 'apply_statuses' ) );
		$in       = $allowed ? "'" . implode( "','", $allowed ) . "'" : "''";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$u = $wpdb->get_row( "SELECT SUM(review = 'new') AS new_, SUM(review = 'exists') AS exists_, SUM(review IS NULL) AS unreviewed FROM {$users}" );
		$owned = "email IS NOT NULL AND email <> ''";
		$r     = $wpdb->get_row( "SELECT
				SUM(review = 'new' AND {$owned} AND status <> 'replaced' AND status IN ({$in}) AND price_id IS NOT NULL) AS new_,
				SUM(review = 'new' AND {$owned} AND status <> 'replaced' AND status IN ({$in}) AND price_id IS NULL) AS unmapped,
				SUM(review = 'new' AND {$owned} AND ( status = 'replaced' OR status NOT IN ({$in}) )) AS excluded,
				SUM(review = 'new' AND NOT ({$owned})) AS unassigned,
				SUM(status <> 'replaced' AND license_key IS NOT NULL AND EXISTS (SELECT 1 FROM {$records} r2 WHERE r2.license_key = {$records}.license_key AND r2.fs_license_id <> {$records}.fs_license_id AND r2.status <> 'replaced')) AS shared_key,
				SUM(key_reissued = 1) AS reissued,
				SUM(review = 'exists') AS exists_,
				SUM(review = 'exists' AND price_id IS NOT NULL) AS linkable,
				SUM(review = 'linked') AS linked,
				SUM(review IS NULL) AS unreviewed
			FROM {$records}" );
		$p = $wpdb->get_results( "SELECT type,
				SUM(review = 'new' AND (type = 'refund' OR price_id IS NOT NULL)) AS new_,
				SUM(review = 'new' AND type = 'payment' AND price_id IS NULL) AS unmapped,
				SUM(review = 'exists') AS exists_,
				SUM(review IS NULL) AS unreviewed
			FROM {$payments} GROUP BY type", OBJECT_K );
		// phpcs:enable

		$i   = static fn( $v ) => (int) $v;
		$pay = static fn( $type ) => [
			'new'        => $i( $p[ $type ]->new_ ?? 0 ),
			'unmapped'   => $i( $p[ $type ]->unmapped ?? 0 ),
			'exists'     => $i( $p[ $type ]->exists_ ?? 0 ),
			'unreviewed' => $i( $p[ $type ]->unreviewed ?? 0 ),
		];

		return [
			'customers' => [
				'new'        => $i( $u->new_ ?? 0 ),
				'exists'     => $i( $u->exists_ ?? 0 ),
				'unreviewed' => $i( $u->unreviewed ?? 0 ),
			],
			'purchases' => [
				'new'        => $i( $r->new_ ?? 0 ),
				'unmapped'   => $i( $r->unmapped ?? 0 ),
				'excluded'   => $i( $r->excluded ?? 0 ),
				'unassigned' => $i( $r->unassigned ?? 0 ),
				'shared_key' => $i( $r->shared_key ?? 0 ),
				'reissued'   => $i( $r->reissued ?? 0 ),
				'exists'     => $i( $r->exists_ ?? 0 ),
				'linkable'   => $i( $r->linkable ?? 0 ),
				'linked'     => $i( $r->linked ?? 0 ),
				'unreviewed' => $i( $r->unreviewed ?? 0 ),
			],
			'payments'  => $pay( 'payment' ),
			'refunds'   => $pay( 'refund' ),
		];
	}

	/** Staged customers for the drill-down list. */
	public static function users( string $review, int $page = 1, int $per_page = 20 ): array {
		global $wpdb;
		$table  = Database::users_table();
		$where  = in_array( $review, [ 'new', 'exists' ], true ) ? $wpdb->prepare( 'review = %s', $review ) : '1=1';
		$offset = max( 0, ( $page - 1 ) * $per_page );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT fs_user_id, email, first_name, last_name, marketing_allowed, created_at, user_id, review FROM {$table} WHERE {$where} ORDER BY fs_user_id DESC LIMIT %d OFFSET %d", $per_page, $offset ) );
		// phpcs:enable

		return [
			'items' => array_map( static fn( $r ) => [
				'fs_user_id'        => (int) $r->fs_user_id,
				'email'             => (string) $r->email,
				'first_name'        => (string) $r->first_name,
				'last_name'         => (string) $r->last_name,
				'marketing_allowed' => null === $r->marketing_allowed ? null : (bool) $r->marketing_allowed,
				'created_at'        => $r->created_at,
				'user_id'           => $r->user_id ? (int) $r->user_id : null,
				'review'            => $r->review,
			], $rows ?: [] ),
			'total' => $total,
		];
	}
}
