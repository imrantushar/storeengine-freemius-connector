<?php

namespace StoreEngineFreemiusConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get filtered Freemius customers into an email campaign: CSV download, or
 * GemCRM contacts tagged `freemius`, `freemius-{status}` and
 * `freemius-plan-{plan}` so segments can be built there.
 */
final class Campaigns {

	const EXPORT_ACTION = 'storeengine_freemius_connector_export';

	public static function init(): void {
		add_action( 'admin_post_' . self::EXPORT_ACTION, [ __CLASS__, 'export_csv' ] );
	}

	public static function export_url( array $filters ): string {
		return add_query_arg( array_merge( $filters, [
			'action'   => self::EXPORT_ACTION,
			'_wpnonce' => wp_create_nonce( self::EXPORT_ACTION ),
		] ), admin_url( 'admin-post.php' ) );
	}

	/** Filters from a GET/REST request, sanitised. */
	public static function filters_from( array $src ): array {
		$status = $src['status'] ?? [];
		if ( is_string( $status ) ) {
			$status = '' === $status ? [] : explode( ',', $status );
		}

		return [
			'status'        => array_map( 'sanitize_key', (array) $status ),
			'fs_plan_id'    => absint( $src['fs_plan_id'] ?? 0 ),
			'billing_cycle' => isset( $src['billing_cycle'] ) && '' !== $src['billing_cycle'] ? absint( $src['billing_cycle'] ) : '',
			'billing'       => sanitize_key( (string) ( $src['billing'] ?? '' ) ),
			'apply_state'   => sanitize_key( (string) ( $src['apply_state'] ?? '' ) ),
			'mapped'        => sanitize_key( (string) ( $src['mapped'] ?? '' ) ),
			'key_reissued'  => ! empty( $src['key_reissued'] ) ? 1 : 0,
			'fs_product_id' => absint( $src['fs_product_id'] ?? 0 ),
			'search'        => sanitize_text_field( (string) ( $src['search'] ?? '' ) ),
			'ids'           => isset( $src['ids'] ) ? array_map( 'absint', (array) ( is_string( $src['ids'] ) ? explode( ',', $src['ids'] ) : $src['ids'] ) ) : [],
			'orderby'       => sanitize_key( (string) ( $src['orderby'] ?? '' ) ),
			'order'         => sanitize_key( (string) ( $src['order'] ?? '' ) ),
		];
	}

	public static function export_csv(): void {
		if ( ! current_user_can( 'manage_storeengine_settings' ) ) {
			wp_die( esc_html__( 'You are not allowed to export customers.', 'storeengine-freemius-connector' ), 403 );
		}
		check_admin_referer( self::EXPORT_ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.
		$filters = self::filters_from( wp_unslash( $_GET ) );
		$columns = [ 'email', 'first_name', 'last_name', 'marketing_allowed', 'status', 'product', 'plan_name', 'billing_cycle', 'licenses', 'amount', 'currency', 'gateway', 'started_at', 'next_payment', 'canceled_at', 'license_expiration', 'fs_user_id', 'fs_subscription_id', 'fs_license_id', 'apply_state', 'se_subscription_id', 'se_license_id', 'key_reissued', 'new_license_key' ];
		$titles  = [];
		foreach ( (array) Settings::get_value( 'products' ) as $product ) {
			$titles[ (int) ( $product['id'] ?? 0 ) ] = (string) ( $product['title'] ?? '' );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=freemius-customers-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $out, $columns );

		$page = 1;
		do {
			$result = Records::query( $filters, $page, 500 );
			foreach ( $result['items'] as $row ) {
				$row['product'] = $titles[ (int) $row['fs_product_id'] ] ?? $row['fs_product_id'];
				// Bundled products get a new StoreEngine key: export it so the
				// customer can be told which key to use from now on.
				$row['new_license_key'] = '';
				if ( ! empty( $row['key_reissued'] ) && $row['se_license_id'] && class_exists( '\\StoreEnginePro\\Addons\\LicenseManagement\\Classes\\License' ) ) {
					try {
						$row['new_license_key'] = ( new \StoreEnginePro\Addons\LicenseManagement\Classes\License( (int) $row['se_license_id'] ) )->get_license_key();
					} catch ( \Throwable $e ) {
						$row['new_license_key'] = '';
					}
				}
				$line = [];
				foreach ( $columns as $col ) {
					$value = $row[ $col ] ?? '';
					if ( 'billing_cycle' === $col ) {
						$value = 0 === $value ? 'lifetime' : ( 12 === $value ? 'annual' : ( 1 === $value ? 'monthly' : $value . 'm' ) );
					} elseif ( is_bool( $value ) ) {
						$value = $value ? 'yes' : 'no';
					}
					// Guard against spreadsheet formula injection.
					$value  = (string) $value;
					$line[] = preg_match( '/^[=+\-@]/', $value ) ? "'" . $value : $value;
				}
				fputcsv( $out, $line );
			}
			++$page;
		} while ( count( $result['items'] ) === 500 );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	public static function gemcrm_available(): bool {
		return class_exists( '\GemCrm\Database\Models\Contact' ) && class_exists( '\GemCrm\Database\Models\Tag' ) && class_exists( '\GemCrm\Database\Utils\QueryBuilder' );
	}

	/**
	 * Create/update GemCRM contacts for the records and tag them.
	 *
	 * @param int[] $ids
	 */
	public static function push_to_gemcrm( array $ids ): array {
		$summary = [ 'created' => 0, 'updated' => 0, 'failed' => 0 ];

		if ( ! self::gemcrm_available() ) {
			return $summary + [ 'error' => __( 'GemCRM is not active.', 'storeengine-freemius-connector' ) ];
		}

		$status_tags = [];
		foreach ( Records::STATUSES as $status ) {
			$status_tags[ $status ] = self::tag_id( 'freemius-' . $status, sprintf( 'Freemius: %s', ucwords( str_replace( '_', ' ', $status ) ) ) );
		}
		$base_tag = self::tag_id( 'freemius', 'Freemius' );

		foreach ( $ids as $id ) {
			$record = Records::get( (int) $id );
			if ( ! $record || ! is_email( (string) $record->email ) ) {
				++$summary['failed'];
				continue;
			}

			try {
				$contact_id = self::contact_id( $record->email );
				if ( $contact_id ) {
					++$summary['updated'];
				} else {
					$contact    = \GemCrm\Database\Models\Contact::create( [
						'email'      => $record->email,
						'first_name' => (string) $record->first_name,
						'last_name'  => (string) $record->last_name,
						// Respect the consent captured in Freemius.
						'status'     => '0' === (string) $record->marketing_allowed ? 'unsubscribed' : 'subscribed',
						'type'       => 'customer',
					] );
					$contact_id = (int) ( $contact['id'] ?? 0 );
					++$summary['created'];
				}

				if ( ! $contact_id ) {
					++$summary['failed'];
					continue;
				}

				// One status tag at a time: drop the old one when it changed.
				foreach ( $status_tags as $status => $tag_id ) {
					if ( $tag_id && $status !== $record->status ) {
						\GemCrm\Database\Models\Tag::detach_single( $contact_id, $tag_id );
					}
				}

				$attach = [ $base_tag, $status_tags[ $record->status ] ?? 0 ];
				if ( $record->plan_name ) {
					$attach[] = self::tag_id( 'freemius-plan-' . sanitize_title( $record->plan_name ), sprintf( 'Freemius plan: %s', $record->plan_name ) );
				}

				foreach ( array_filter( $attach ) as $tag_id ) {
					\GemCrm\Database\Models\Tag::attach_single( $contact_id, (int) $tag_id );
				}
			} catch ( \Throwable $e ) {
				++$summary['failed'];
			}
		}

		return $summary;
	}

	private static function contact_id( string $email ): int {
		return (int) \GemCrm\Database\Utils\QueryBuilder::ins()
			->from( 'gemcrm_contacts' )
			->where( 'email', '=', $email )
			->value( 'id' );
	}

	private static function tag_id( string $slug, string $title ): int {
		static $cache = [];
		if ( isset( $cache[ $slug ] ) ) {
			return $cache[ $slug ];
		}

		$id = (int) \GemCrm\Database\Utils\QueryBuilder::ins()
			->from( 'gemcrm_labels' )
			->where( 'type', '=', 'tag' )
			->where( 'slug', '=', $slug )
			->value( 'id' );

		if ( ! $id ) {
			try {
				$tag = \GemCrm\Database\Models\Tag::create( [
					'title' => $title,
					'slug'  => $slug,
				] );
				$id  = (int) ( $tag['id'] ?? 0 );
			} catch ( \Throwable $e ) {
				$id = 0;
			}
		}

		$cache[ $slug ] = $id;

		return $id;
	}
}
