<?php

namespace StoreEngineFreemiusConnector;

use StoreEngine\Utils\Helper;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Freemius affiliates (CSV exported from the Freemius dashboard) → StoreEngine
 * Affiliate addon. Ported from StoreEngine Pro's old Freemius import.
 *
 * Two steps, like the main import:
 *  1. upload()       parses the file, checks every row against the store and
 *                    returns how many are new / already affiliates;
 *  2. import_chunk() is called chunk by chunk (30 rows) once the admin accepts.
 *
 * Existing affiliates are skipped. (The old import added the Freemius balance
 * to them again, so running it twice doubled their balance.)
 */
final class AffiliateImport {

	const CHUNK   = 30;
	const EXPIRES = 4 * HOUR_IN_SECONDS;
	const HEADER  = [ 'id', 'plugin_id', 'email', 'first', 'last', 'state', 'status', 'paypal_email', 'balance_for_date', 'balance', 'net', 'currency', 'notes', 'updated', 'created' ];

	public static function available(): bool {
		return class_exists( Helper::class ) && Helper::get_addon_active_status( 'affiliate' );
	}

	/**
	 * @param array|null $file Uploaded file ($_FILES entry).
	 * @return array|WP_Error {token, total, new, exists, chunks, rows: preview}
	 */
	public static function upload( $file ) {
		if ( ! self::available() ) {
			return new WP_Error( 'freemius_affiliate_off', __( 'Turn on the Affiliate addon first.', 'storeengine-freemius-connector' ) );
		}
		if ( ! is_array( $file ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'freemius_no_file', __( 'No file was uploaded.', 'storeengine-freemius-connector' ) );
		}
		if ( (int) $file['size'] > 20 * MB_IN_BYTES ) {
			return new WP_Error( 'freemius_file_size', __( 'File too large. Maximum size is 20MB.', 'storeengine-freemius-connector' ) );
		}
		if ( 'csv' !== strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'freemius_file_type', __( 'Only CSV files are allowed.', 'storeengine-freemius-connector' ) );
		}

		// Read straight from the upload's temp file; nothing is kept on disk.
		$fp = fopen( $file['tmp_name'], 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fp ) {
			return new WP_Error( 'freemius_file_read', __( 'Unable to open file for reading.', 'storeengine-freemius-connector' ) );
		}

		$header = fgetcsv( $fp );
		if ( ! is_array( $header ) || array_map( 'trim', $header ) !== self::HEADER ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			return new WP_Error( 'freemius_file_header', __( 'This is not a Freemius affiliates export (the CSV header does not match).', 'storeengine-freemius-connector' ) );
		}

		$rows = [];
		while ( false !== ( $row = fgetcsv( $fp ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( empty( $row ) || count( $row ) < 15 || ! is_email( trim( (string) $row[2] ) ) ) {
				continue;
			}

			$email  = sanitize_email( trim( (string) $row[2] ) );
			$rows[] = [
				'email'        => $email,
				'first_name'   => sanitize_text_field( (string) $row[3] ),
				'last_name'    => sanitize_text_field( (string) $row[4] ),
				'status'       => sanitize_key( (string) $row[6] ),
				'paypal_email' => sanitize_email( (string) $row[7] ),
				'balance'      => (float) $row[9],
				'created_at'   => Records::dt( $row[14] ) ?? Records::now(),
				'exists'       => self::affiliate_id_for_email( $email ) > 0,
			];
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$token  = wp_generate_password( 16, false );
		$chunks = array_chunk( $rows, self::CHUNK );
		foreach ( $chunks as $i => $chunk ) {
			set_transient( self::key( $token, $i ), $chunk, self::EXPIRES );
		}

		$exists = count( array_filter( $rows, static fn( $r ) => $r['exists'] ) );

		return [
			'token'   => $token,
			'total'   => count( $rows ),
			'new'     => count( $rows ) - $exists,
			'exists'  => $exists,
			'chunks'  => count( $chunks ),
			'preview' => array_map( static fn( $r ) => [
				'email'   => $r['email'],
				'name'    => trim( $r['first_name'] . ' ' . $r['last_name'] ),
				'status'  => $r['status'],
				'balance' => $r['balance'],
				'exists'  => $r['exists'],
			], array_slice( $rows, 0, 50 ) ),
		];
	}

	/**
	 * Import one chunk of an uploaded file.
	 *
	 * @return array|WP_Error {imported, skipped, errors: string[]}
	 */
	public static function import_chunk( string $token, int $chunk ) {
		if ( ! self::available() ) {
			return new WP_Error( 'freemius_affiliate_off', __( 'Turn on the Affiliate addon first.', 'storeengine-freemius-connector' ) );
		}

		$rows = '' !== $token ? get_transient( self::key( $token, $chunk ) ) : false;
		if ( ! is_array( $rows ) ) {
			return new WP_Error( 'freemius_affiliate_expired', __( 'This upload has expired or was already imported. Upload the file again.', 'storeengine-freemius-connector' ) );
		}

		$result = [
			'imported' => 0,
			'skipped'  => 0,
			'errors'   => [],
		];

		Billing::quietly( static function () use ( $rows, &$result ) {
			foreach ( $rows as $row ) {
				$outcome = self::import_row( $row );
				if ( is_wp_error( $outcome ) ) {
					$result['errors'][] = $row['email'] . ': ' . $outcome->get_error_message();
				} elseif ( 'skipped' === $outcome ) {
					++$result['skipped'];
				} else {
					++$result['imported'];
				}
			}
		} );

		delete_transient( self::key( $token, $chunk ) );

		return $result;
	}

	/**
	 * @return string|WP_Error 'imported' | 'skipped'
	 */
	private static function import_row( array $row ) {
		global $wpdb;

		// Checked again at import time: an earlier chunk may have added it.
		if ( self::affiliate_id_for_email( $row['email'] ) ) {
			return 'skipped';
		}

		$user = get_user_by( 'email', $row['email'] );
		if ( ! $user ) {
			$base     = sanitize_user( (string) strstr( $row['email'], '@', true ), true );
			$base     = $base ? $base : 'affiliate';
			$username = $base;
			$i        = 1;
			while ( username_exists( $username ) ) {
				$username = $base . ++$i;
			}

			$user_id = wp_insert_user( [
				'user_login'      => $username,
				'user_pass'       => wp_generate_password( 24 ),
				'user_email'      => $row['email'],
				'first_name'      => $row['first_name'],
				'last_name'       => $row['last_name'],
				'user_registered' => $row['created_at'],
				'role'            => 'storeengine_affiliate',
			] );
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}
			$user = get_user_by( 'id', $user_id );
		}

		if ( $row['paypal_email'] ) {
			update_user_meta( $user->ID, 'storeengine_affiliate_withdraw_paypal_email', $row['paypal_email'] );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( "{$wpdb->prefix}storeengine_affiliates", [
			'user_id'         => $user->ID,
			// NULL = follow the global commission settings.
			'commission_type' => null,
			'commission_rate' => null,
			'status'          => in_array( $row['status'], [ 'active', 'inactive', 'pending' ], true ) ? $row['status'] : 'inactive',
		] );
		$affiliate_id = (int) $wpdb->insert_id;
		if ( ! $affiliate_id ) {
			return new WP_Error( 'freemius_affiliate_db', $wpdb->last_error ? $wpdb->last_error : __( 'Could not create the affiliate.', 'storeengine-freemius-connector' ) );
		}

		$wpdb->insert( "{$wpdb->prefix}storeengine_affiliate_referrals", [
			'affiliate_id'     => $affiliate_id,
			'referral_code'    => $user->user_login,
			'referral_post_id' => Helper::get_settings( 'shop_page' ),
			'click_counts'     => 0,
			'created_at'       => $row['created_at'],
		] );
		$referral_id = (int) $wpdb->insert_id;
		if ( ! $referral_id ) {
			return new WP_Error( 'freemius_affiliate_db', $wpdb->last_error ? $wpdb->last_error : __( 'Could not create the affiliate referral link.', 'storeengine-freemius-connector' ) );
		}

		$wpdb->insert( "{$wpdb->prefix}storeengine_affiliate_report", [
			'affiliate_id'      => $affiliate_id,
			'referral_id'       => $referral_id,
			'total_clicks'      => 0,
			'total_sales'       => 0,
			'total_commissions' => (float) $row['balance'],
			'current_balance'   => (float) $row['balance'],
		] );
		// phpcs:enable

		update_user_meta( $user->ID, '_freemius_affiliate_imported', 1 );

		return 'imported';
	}

	private static function affiliate_id_for_email( string $email ): int {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT affiliate_id FROM {$wpdb->prefix}storeengine_affiliates WHERE user_id = %d LIMIT 1", $user->ID ) );
	}

	private static function key( string $token, int $chunk ): string {
		return 'sefc_aff_' . md5( $token ) . '_' . $chunk;
	}
}
