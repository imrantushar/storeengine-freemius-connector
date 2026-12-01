<?php

namespace StoreEngineFreemiusConnector;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The accepted import. After the Reviewer has marked what is new, the admin
 * picks what to bring in and this runs it chunk by chunk in the background:
 *
 *   customers → purchases (subscriptions + licenses) → link existing
 *   → payments (orders) → refunds
 *
 * Only items reviewed as `new` are created. `exists` items are never created
 * again; with "link" on, already-imported subscriptions are switched to
 * Freemius billing so they stop going on hold.
 */
final class Importer {

	const HOOK   = 'storeengine_freemius_connector/import_step';
	const OPTION = 'storeengine_freemius_connector_import';
	const PHASES = [ 'customers', 'purchases', 'link', 'payments', 'refunds' ];
	const CHUNK  = 20;

	public static function init(): void {
		add_action( self::HOOK, [ __CLASS__, 'step' ] );
	}

	public static function state(): array {
		$state = get_option( self::OPTION, [] );

		return array_merge( [
			'running'     => false,
			'phases'      => [],
			'phase_index' => 0,
			'after_id'    => 0,
			'after_sort'  => '',
			'totals'      => [],
			'done'        => [],
			'imported'    => 0,
			'skipped'     => 0,
			'errors'      => 0,
			'started_at'  => null,
			'finished_at' => null,
			'error'       => null,
		], is_array( $state ) ? $state : [] );
	}

	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * @param array $options { customers, purchases, link, payments: bool }
	 * @return array|WP_Error
	 */
	public static function start( array $options ) {
		if ( ! Reviewer::is_complete() ) {
			return new WP_Error( 'freemius_review_first', __( 'Run the review first, so only new data is imported.', 'storeengine-freemius-connector' ) );
		}
		if ( self::state()['running'] || Applier::state()['running'] ) {
			return new WP_Error( 'freemius_import_running', __( 'An import is already running.', 'storeengine-freemius-connector' ) );
		}

		$phases = [];
		if ( ! empty( $options['customers'] ) ) {
			$phases[] = 'customers';
		}
		if ( ! empty( $options['purchases'] ) ) {
			$phases[] = 'purchases';
		}
		if ( ! empty( $options['link'] ) ) {
			$phases[] = 'link';
		}
		if ( ! empty( $options['payments'] ) ) {
			$phases[] = 'payments';
			$phases[] = 'refunds';
		}
		if ( ! $phases ) {
			return new WP_Error( 'freemius_nothing_selected', __( 'Choose what to import.', 'storeengine-freemius-connector' ) );
		}

		$totals = [];
		foreach ( $phases as $phase ) {
			$totals[ $phase ] = self::count( $phase );
		}

		self::save( [
			'running'     => true,
			'phases'      => $phases,
			'phase_index' => 0,
			'after_id'    => 0,
			'after_sort'  => '',
			'totals'      => $totals,
			'done'        => array_fill_keys( $phases, 0 ),
			'imported'    => 0,
			'skipped'     => 0,
			'errors'      => 0,
			'started_at'  => Records::now(),
			'finished_at' => null,
			'error'       => null,
		] );

		Jobs::enqueue( self::HOOK );

		return self::state();
	}

	public static function cancel(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
		$state = self::state();
		if ( $state['running'] ) {
			$state['running']     = false;
			$state['finished_at'] = Records::now();
			self::save( $state );
		}
	}

	/** SQL for the rows a phase works on (id column + WHERE). */
	private static function source( string $phase ): array {
		global $wpdb;
		$allowed = array_map( 'esc_sql', (array) Settings::get_value( 'apply_statuses' ) );
		$in      = $allowed ? "'" . implode( "','", $allowed ) . "'" : "''";

		switch ( $phase ) {
			case 'customers':
				return [ Database::users_table(), 'fs_user_id', "review = 'new' AND email <> ''", 'created_at' ];
			case 'purchases':
				// Licenses nobody claimed (no Freemius user) have no customer to give them to.
				return [ Database::records_table(), 'id', "review = 'new' AND email IS NOT NULL AND email <> '' AND status <> 'replaced' AND status IN ({$in}) AND price_id IS NOT NULL AND billing = 'freemius'", 'started_at' ];
			case 'link':
				return [ Database::records_table(), 'id', "review = 'exists' AND price_id IS NOT NULL AND billing = 'freemius'", 'started_at' ];
			case 'payments':
				return [ Database::payments_table(), 'id', "review = 'new' AND type = 'payment' AND price_id IS NOT NULL", 'created' ];
			case 'refunds':
				return [ Database::payments_table(), 'id', "review = 'new' AND type = 'refund'", 'created' ];
		}

		return [ '', '', '0=1', '' ];
	}

	public static function count( string $phase ): int {
		global $wpdb;
		[ $table, , $where ] = self::source( $phase );
		if ( ! $table ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
	}

	/** One chunk; skipped when another request is already running one. */
	public static function step(): void {
		Jobs::with_lock( 'import', [ __CLASS__, 'run_step' ] );
	}

	public static function run_step(): void {
		$state = self::state();
		if ( ! $state['running'] ) {
			return;
		}

		$phase = $state['phases'][ $state['phase_index'] ] ?? null;
		if ( ! $phase ) {
			$state['running']     = false;
			$state['finished_at'] = Records::now();
			self::save( $state );

			return;
		}

		global $wpdb;
		[ $table, $key, $where ] = self::source( $phase );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		// Oldest first (Freemius lists newest first), so StoreEngine IDs follow
		// the real dates. Cursor = (date, id) so equal dates never repeat or skip.
		[ , , , $date_col ] = self::source( $phase );
		$sort  = "COALESCE({$date_col}, '1970-01-01 00:00:00')";
		$after = (string) ( $state['after_sort'] ?? '' );
		$rows  = '' === $after
			? $wpdb->get_results( $wpdb->prepare( "SELECT {$key} AS k, {$sort} AS d FROM {$table} WHERE {$where} ORDER BY {$sort} ASC, {$key} ASC LIMIT %d", self::CHUNK ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT {$key} AS k, {$sort} AS d FROM {$table} WHERE ( {$sort} > %s OR ( {$sort} = %s AND {$key} > %d ) ) AND {$where} ORDER BY {$sort} ASC, {$key} ASC LIMIT %d", $after, $after, (int) $state['after_id'], self::CHUNK ) );
		$ids   = [];
		$dates = [];
		foreach ( (array) $rows as $row ) {
			$ids[]                   = (int) $row->k;
			$dates[ (int) $row->k ] = (string) $row->d;
		}

		foreach ( $ids as $id ) {
			try {
				$result = self::run_one( $phase, $id );
			} catch ( \Throwable $e ) {
				$result = new WP_Error( 'freemius_import_failed', $e->getMessage() );
			}

			if ( is_wp_error( $result ) ) {
				++$state['errors'];
			} elseif ( 'skipped' === $result ) {
				++$state['skipped'];
			} else {
				++$state['imported'];
			}

			$state['done'][ $phase ] = ( $state['done'][ $phase ] ?? 0 ) + 1;
			$state['after_id']       = $id;
			$state['after_sort']     = $dates[ $id ];
			// Save per item so progress survives a timeout mid-chunk.
			self::save( $state );
		}

		if ( count( $ids ) < self::CHUNK ) {
			++$state['phase_index'];
			$state['after_id']   = 0;
			$state['after_sort'] = '';
			if ( ! isset( $state['phases'][ $state['phase_index'] ] ) ) {
				$state['running']     = false;
				$state['finished_at'] = Records::now();
				self::save( $state );

				do_action( 'storeengine_freemius_connector/import_finished', $state );

				return;
			}
		}

		self::save( $state );
		Jobs::enqueue( self::HOOK );
	}

	/**
	 * @return string|WP_Error
	 */
	private static function run_one( string $phase, int $id ) {
		switch ( $phase ) {
			case 'customers':
				$user = Records::get_user( $id );
				if ( ! $user || ! is_email( (string) $user->email ) ) {
					return 'skipped';
				}
				$user_id = Billing::quietly( static fn() => Applier::ensure_user( $user ) );
				if ( is_wp_error( $user_id ) ) {
					return $user_id;
				}
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( Database::users_table(), [ 'review' => 'exists', 'user_id' => (int) $user_id ], [ 'fs_user_id' => $id ] );

				return 'imported';

			case 'purchases':
			case 'link':
				$result = Applier::apply( $id, 'purchases' === $phase );
				if ( 'applied' === $result ) {
					Records::update( $id, [ 'review' => 'linked' ] );
				}

				return $result;

			case 'payments':
			case 'refunds':
				return PaymentImporter::import( $id );
		}

		return 'skipped';
	}
}
