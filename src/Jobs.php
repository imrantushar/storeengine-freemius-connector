<?php

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared plumbing for the chunked background jobs (fetch, review, import,
 * apply).
 *
 * A chunk can run from two places: Action Scheduler (background, also when
 * the page is closed) and the admin page's "tick" while it is open — so a
 * site whose WP-Cron/loopback is broken still progresses. A MySQL named lock
 * makes sure the same job never runs two chunks at once (add_option() is not
 * a mutex).
 */
final class Jobs {

	/**
	 * Run $callback holding the job's lock. Returns false when another
	 * request is already running a chunk of this job.
	 */
	public static function with_lock( string $job, callable $callback ): bool {
		global $wpdb;
		$name = 'sefc_' . md5( $wpdb->prefix . $job );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) {
			return false;
		}

		try {
			$callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}

		return true;
	}

	/** Queue the next background chunk unless one is already waiting. */
	public static function enqueue( string $hook ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		$pending = function_exists( 'as_get_scheduled_actions' )
			? as_get_scheduled_actions( [
				'hook'     => $hook,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			], 'ids' )
			: [];

		if ( ! $pending ) {
			as_enqueue_async_action( $hook, [], Fetcher::GROUP );
		}
	}

	/**
	 * Run one chunk of whichever job is running (admin page tick).
	 *
	 * @return string|null The job that ran, or null.
	 */
	public static function tick(): ?string {
		$jobs = [
			'fetch'  => [ Fetcher::class, Fetcher::state()['running'] ],
			'review' => [ Reviewer::class, Reviewer::state()['running'] ],
		];
		if ( Connector::dependencies_met() ) {
			$jobs['import'] = [ Importer::class, Importer::state()['running'] ];
			$jobs['apply']  = [ Applier::class, Applier::state()['running'] ];
		}

		foreach ( $jobs as $name => [ $class, $running ] ) {
			if ( $running ) {
				$class === Applier::class ? Applier::batch() : $class::step();

				return $name;
			}
		}

		return null;
	}
}
