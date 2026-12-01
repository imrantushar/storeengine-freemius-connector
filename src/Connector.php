<?php
/**
 * Plugin bootstrap.
 *
 * Moves a Freemius customer base onto StoreEngine without breaking the
 * subscriptions Freemius still bills:
 *
 *  1. Fetch   — pull plans, users, subscriptions and licenses into local
 *               staging tables (nothing is created in StoreEngine yet).
 *  2. Map     — pair every Freemius plan × pricing × billing cycle with a
 *               StoreEngine product + price.
 *  3. Records — one row per customer purchase with its package and status
 *               (active, cancelled, expired …) for filtering and campaigns.
 *  4. Apply   — create or adopt StoreEngine subscriptions + licenses marked
 *               "billed via Freemius". StoreEngine never charges them; the
 *               webhook and a daily sync mirror what Freemius does.
 *
 * @package StoreEngineFreemiusConnector
 */

namespace StoreEngineFreemiusConnector;

use StoreEngine\Utils\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Connector {

	const PAGE_SLUG = 'storeengine-freemius-connector';

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( ! self::storeengine_active() ) {
			add_action( 'admin_notices', [ __CLASS__, 'missing_storeengine_notice' ] );

			return;
		}

		Database::maybe_install();
		Api\AdminController::init();
		Api\WebhookController::init();
		Assets::init();
		// Fetching, mapping and reviewing only need StoreEngine core.
		Fetcher::init();
		Reviewer::init();
		// Verify what is new as soon as fresh Freemius data has landed.
		add_action( 'storeengine_freemius_connector/fetch_finished', [ Reviewer::class, 'start' ] );

		add_action( 'admin_menu', [ __CLASS__, 'register_menu' ] );
		add_action( 'admin_notices', [ __CLASS__, 'dependency_notice' ] );

		// Subscriptions and licenses only exist with the Subscription addon and
		// StoreEngine Pro's License Management addon.
		if ( self::dependencies_met() ) {
			Billing::init();
			Applier::init();
			Importer::init();
			Reconciler::init();

			add_action( 'init', [ Reconciler::class, 'schedule_daily' ], 20 );
		}
	}

	public static function storeengine_active(): bool {
		return class_exists( Helper::class ) && function_exists( 'as_enqueue_async_action' );
	}

	public static function dependencies_met(): bool {
		return self::storeengine_active()
			&& class_exists( '\StoreEngine\Addons\Subscription\Classes\Subscription' )
			&& class_exists( '\StoreEnginePro\Addons\LicenseManagement\Classes\License' )
			&& Helper::get_addon_active_status( 'subscription' )
			&& Helper::get_addon_active_status( 'license-management', true );
	}

	/** Addons the import needs, with whether each is on. */
	const REQUIRED_ADDONS = [
		'subscription'       => 'Subscription',
		'license-management' => 'License Management',
	];

	public static function pro_active(): bool {
		return defined( 'STOREENGINE_PRO_VERSION' ) || class_exists( '\\StoreEnginePro' );
	}

	/**
	 * Required addons that are off.
	 *
	 * @return array [{slug, label, pro}]
	 */
	public static function missing_addons(): array {
		if ( ! self::storeengine_active() ) {
			return [];
		}

		$missing = [];
		foreach ( self::REQUIRED_ADDONS as $slug => $label ) {
			$pro = 'license-management' === $slug;
			if ( ! Helper::get_addon_active_status( $slug, $pro ) ) {
				$missing[] = [
					'slug'  => $slug,
					'label' => $label,
					'pro'   => $pro,
				];
			}
		}

		return $missing;
	}

	/**
	 * Turn the required addons on through StoreEngine's own API (same path as
	 * its Addons page: saves the flag and fires the addon's activation hook,
	 * which installs its tables).
	 *
	 * @return array|\WP_Error Slugs turned on.
	 */
	public static function activate_addons() {
		$missing = self::missing_addons();
		if ( ! $missing ) {
			return [];
		}

		if ( array_filter( $missing, static fn( $a ) => $a['pro'] ) && ! self::pro_active() ) {
			return new \WP_Error( 'freemius_pro_inactive', __( 'License Management is part of StoreEngine Pro. Install and activate StoreEngine Pro first.', 'storeengine-freemius-connector' ) );
		}
		if ( ! class_exists( '\\StoreEngine\\Addons' ) || ! method_exists( '\\StoreEngine\\Addons', 'activate' ) ) {
			return new \WP_Error( 'freemius_addons_api', __( 'This StoreEngine version can’t turn addons on from here. Turn them on under StoreEngine → Add-ons.', 'storeengine-freemius-connector' ) );
		}

		$done = [];
		foreach ( $missing as $addon ) {
			$result = \StoreEngine\Addons::activate( $addon['slug'] );
			if ( is_wp_error( $result ) && 'addon_already_activated' !== $result->get_error_code() ) {
				return $result;
			}
			$done[] = $addon['slug'];
		}

		return $done;
	}

	public static function missing_storeengine_notice(): void {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			wp_kses_post( __( '<strong>StoreEngine Freemius Connector</strong> needs StoreEngine to be installed and active.', 'storeengine-freemius-connector' ) )
		);
	}

	public static function dependency_notice(): void {
		if ( self::dependencies_met() || ! current_user_can( 'manage_storeengine_settings' ) ) {
			return;
		}
		// The connector page shows its own notice with a "Turn on" button.
		if ( isset( $_GET['page'] ) && self::PAGE_SLUG === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'StoreEngine Freemius Connector needs StoreEngine Pro with the Subscription and License Management addons turned on to import and sync subscriptions.', 'storeengine-freemius-connector' ),
			esc_url( self::page_url() ),
			esc_html__( 'Open Freemius Connector', 'storeengine-freemius-connector' )
		);
	}

	/**
	 * Own top-level menu, outside the StoreEngine menu.
	 */
	public static function register_menu(): void {
		add_menu_page(
			__( 'Freemius Connector', 'storeengine-freemius-connector' ),
			__( 'Freemius Connector', 'storeengine-freemius-connector' ),
			'manage_storeengine_settings',
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ],
			self::menu_icon(),
			58
		);
	}

	public static function render_page(): void {
		echo '<div class="wrap sefc-wrap"><div id="sefc-root"><p>' . esc_html__( 'Loading…', 'storeengine-freemius-connector' ) . '</p></div></div>';
	}

	public static function page_url( array $args = [] ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
	}

	/** Plug-and-socket glyph as a data URI so it follows the admin colour scheme. */
	private static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="black"><path d="M7 1a1 1 0 0 1 1 1v3h4V2a1 1 0 1 1 2 0v3h1a1 1 0 0 1 1 1v3a6 6 0 0 1-5 5.91V18a1 1 0 1 1-2 0v-3.09A6 6 0 0 1 4 9V6a1 1 0 0 1 1-1h1V2a1 1 0 0 1 1-1z"/></svg>';

		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			Reconciler::unschedule_daily();
			Fetcher::cancel();
			Reviewer::cancel();
			Importer::cancel();
		}
	}
}
