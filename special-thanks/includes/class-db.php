<?php
/**
 * Database layer for Sponsor Ledger.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SL_DB {

	public static function orders_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sponsor_ledger_orders';
	}

	public static function audit_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sponsor_ledger_audit_logs';
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$orders_table    = self::orders_table();
		$audit_table     = self::audit_table();

		$sql_orders = "CREATE TABLE {$orders_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			out_trade_no varchar(64) NOT NULL,
			gateway varchar(32) NOT NULL,
			gateway_trade_no varchar(128) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			display_name varchar(64) NOT NULL DEFAULT '匿名支持者',
			is_anonymous tinyint(1) NOT NULL DEFAULT 0,
			message varchar(255) NOT NULL DEFAULT '',
			amount_fen bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			is_visible tinyint(1) NOT NULL DEFAULT 1,
			qr_code text NULL,
			pay_url text NULL,
			config_fingerprint varchar(32) NOT NULL DEFAULT '',
			client_ip varchar(45) NOT NULL DEFAULT '',
			paid_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY out_trade_no (out_trade_no),
			KEY status_visible_paid (status, is_visible, paid_at),
			KEY amount_fen (amount_fen)
		) {$charset_collate};";

		$sql_audit = "CREATE TABLE {$audit_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_type varchar(48) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			client_ip varchar(45) NOT NULL DEFAULT '',
			detail text NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_type (event_type),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_orders );
		dbDelta( $sql_audit );
	}

	/**
	 * Insert a new pending order.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function create_order( array $data ): bool {
		global $wpdb;
		$now = current_time( 'mysql' );
		$inserted = $wpdb->insert(
			self::orders_table(),
			array(
				'out_trade_no'       => sanitize_text_field( (string) $data['out_trade_no'] ),
				'gateway'            => sanitize_text_field( (string) $data['gateway'] ),
				'user_id'            => absint( $data['user_id'] ?? 0 ),
				'display_name'       => sl_safe_substr( sanitize_text_field( (string) $data['display_name'] ), 0, 40 ),
				'is_anonymous'       => ! empty( $data['is_anonymous'] ) ? 1 : 0,
				'message'            => sl_safe_substr( sanitize_text_field( (string) ( $data['message'] ?? '' ) ), 0, 140 ),
				'amount_fen'         => absint( $data['amount_fen'] ),
				'status'             => 'pending',
				'is_visible'         => 1,
				'qr_code'            => isset( $data['qr_code'] ) ? esc_url_raw( (string) $data['qr_code'] ) : '',
				'pay_url'            => isset( $data['pay_url'] ) ? esc_url_raw( (string) $data['pay_url'] ) : '',
				'config_fingerprint' => sanitize_text_field( (string) ( $data['config_fingerprint'] ?? '' ) ),
				'client_ip'          => SL_Security_Vault::get_client_ip(),
				'created_at'         => $now,
				'updated_at'         => $now,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return false !== $inserted;
	}


	/**
	 * Insert a manually added historical/offline thank-you record (already paid).
	 *
	 * @param array<string, mixed> $data
	 */
	public static function add_manual_order( array $data ): bool {
		global $wpdb;
		$now = current_time( 'mysql' );
		$status = ( isset( $data['status'] ) && 'pending' === $data['status'] ) ? 'pending' : 'paid';
		$is_visible = array_key_exists( 'is_visible', $data ) ? ( ! empty( $data['is_visible'] ) ? 1 : 0 ) : 1;
		$paid_at = 'paid' === $status
			? ( ! empty( $data['paid_at'] ) ? sanitize_text_field( (string) $data['paid_at'] ) : $now )
			: null;
		$created_at = ! empty( $data['created_at'] ) ? sanitize_text_field( (string) $data['created_at'] ) : ( $paid_at ?: $now );
		$out_trade_no = ! empty( $data['out_trade_no'] )
			? sanitize_text_field( (string) $data['out_trade_no'] )
			: ( 'MANUAL' . gmdate( 'YmdHis' ) . strtoupper( bin2hex( random_bytes( 4 ) ) ) );

		$inserted = $wpdb->insert(
			self::orders_table(),
			array(
				'out_trade_no'       => $out_trade_no,
				'gateway'            => sanitize_key( (string) ( $data['gateway'] ?? 'manual_other' ) ),
				'gateway_trade_no'   => sanitize_text_field( (string) ( $data['gateway_trade_no'] ?? 'manual' ) ),
				'user_id'            => absint( $data['user_id'] ?? 0 ),
				'display_name'       => sl_safe_substr( sanitize_text_field( (string) ( $data['display_name'] ?? '匿名支持者' ) ), 0, 40 ),
				'is_anonymous'       => ! empty( $data['is_anonymous'] ) ? 1 : 0,
				'message'            => sl_safe_substr( sanitize_text_field( (string) ( $data['message'] ?? '' ) ), 0, 140 ),
				'amount_fen'         => absint( $data['amount_fen'] ),
				'status'             => $status,
				'is_visible'         => $is_visible,
				'qr_code'            => '',
				'pay_url'            => '',
				'config_fingerprint' => sanitize_text_field( (string) ( $data['config_fingerprint'] ?? 'MANUAL' ) ),
				'client_ip'          => SL_Security_Vault::get_client_ip(),
				'paid_at'            => $paid_at,
				'created_at'         => $created_at,
				'updated_at'         => $now,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return false !== $inserted;
	}

	/**
	 * Delete an order record by ID.
	 */
	public static function delete_order( int $id ): bool {
		global $wpdb;
		$deleted = $wpdb->delete( self::orders_table(), array( 'id' => $id ), array( '%d' ) );
		return false !== $deleted && $deleted > 0;
	}

	/**
	 * Bulk update visibility of multiple order records.
	 *
	 * @param array<int, int> $ids
	 */
	public static function bulk_set_visibility( array $ids, bool $visible ): int {
		global $wpdb;
		$clean = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $clean ) ) {
			return 0;
		}
		$table = self::orders_table();
		$placeholders = implode( ',', array_fill( 0, count( $clean ), '%d' ) );
		$args = array_merge( array( $visible ? 1 : 0, current_time( 'mysql' ) ), $clean );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET is_visible = %d, updated_at = %s WHERE id IN ({$placeholders})", $args ) );
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Bulk delete multiple order records.
	 *
	 * @param array<int, int> $ids
	 */
	public static function bulk_delete_orders( array $ids ): int {
		global $wpdb;
		$clean = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $clean ) ) {
			return 0;
		}
		$table = self::orders_table();
		$placeholders = implode( ',', array_fill( 0, count( $clean ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $clean ) );
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Fetch order by merchant out_trade_no.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get_order_by_no( string $out_trade_no ): ?array {
		global $wpdb;
		$table = self::orders_table();
		$row = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT * FROM {$table} WHERE out_trade_no = %s LIMIT 1", $out_trade_no ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Atomically mark a pending order as paid (idempotent).
	 * Returns true if transitioned from pending -> paid.
	 */
	public static function mark_order_paid( string $out_trade_no, string $gateway_trade_no = '' ): bool {
		global $wpdb;
		$table = self::orders_table();
		$now   = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"UPDATE {$table} SET status = 'paid', gateway_trade_no = %s, paid_at = %s, updated_at = %s WHERE out_trade_no = %s AND status = 'pending'",
			sanitize_text_field( $gateway_trade_no ),
			$now,
			$now,
			$out_trade_no
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$updated = $wpdb->query( $sql );
		return $updated === 1;
	}

	/**
	 * Update payment material (qr_code / pay_url) on a pending order.
	 */
	public static function update_order_payment_material( string $out_trade_no, string $qr_code, string $pay_url = '' ): void {
		global $wpdb;
		$wpdb->update(
			self::orders_table(),
			array(
				'qr_code'    => $qr_code,
				'pay_url'    => $pay_url,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'out_trade_no' => $out_trade_no ),
			array( '%s', '%s', '%s' ),
			array( '%s' )
		);
	}

	/**
	 * Toggle public visibility of a supporter record (admin moderation).
	 */
	public static function set_order_visibility( int $id, bool $visible ): bool {
		global $wpdb;
		$res = $wpdb->update(
			self::orders_table(),
			array(
				'is_visible' => $visible ? 1 : 0,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		return false !== $res;
	}

	/**
	 * Get paid & visible orders for the public sponsor wall.
	 *
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int, page: int}
	 */
	public static function get_paid_orders( int $page = 1, int $per_page = 12, string $sort = 'newest' ): array {
		global $wpdb;
		$table    = self::orders_table();
		$page     = max( 1, $page );
		$per_page = max( 1, min( 50, $per_page ) );
		$offset   = ( $page - 1 ) * $per_page;

		$order_by = ( 'amount' === $sort )
			? 'amount_fen DESC, paid_at DESC'
			: 'paid_at DESC, id DESC';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'paid' AND is_visible = 1" );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT id, user_id, display_name, is_anonymous, message, amount_fen, gateway, paid_at FROM {$table} WHERE status = 'paid' AND is_visible = 1 ORDER BY {$order_by} LIMIT %d OFFSET %d",
				$per_page,
				$offset
			),
			ARRAY_A
		);

		$items = array();
		foreach ( (array) $rows as $row ) {
			$amount     = number_format( ( (int) $row['amount_fen'] ) / 100, 2, '.', '' );
			$uid        = (int) ( $row['user_id'] ?? 0 );
			$clean_name = trim( (string) ( $row['display_name'] ?? '' ) );
			$is_anon    = ( $uid <= 0 ) || ! empty( $row['is_anonymous'] ) || in_array( $clean_name, array( '匿名', '匿名支持者' ), true );
			$avatar_url = ( $uid > 0 && ! $is_anon ) ? (string) get_avatar_url( $uid, array( 'size' => 72 ) ) : '';
			$items[] = array(
				'id'           => (int) $row['id'],
				'user_id'      => $uid,
				'avatar_url'   => $avatar_url,
				'display_name' => $row['display_name'] !== '' ? $row['display_name'] : '匿名支持者',
				'is_anonymous' => $is_anon,
				'message'      => (string) $row['message'],
				'amount'       => $amount,
				'amount_num'   => ( (int) $row['amount_fen'] ) / 100,
				'gateway'      => (string) $row['gateway'],
				'paid_at'      => (string) $row['paid_at'],
				'paid_date'    => $row['paid_at'] ? mysql2date( 'Y年n月j日', (string) $row['paid_at'] ) : '',
			);
		}

		return array(
			'items' => $items,
			'total' => $total,
			'pages' => max( 1, (int) ceil( $total / $per_page ) ),
			'page'  => $page,
		);
	}

	/**
	 * Summary stats for the sponsor wall header.
	 *
	 * @return array{count: int, total_amount: string, total_fen: int}
	 */
	public static function get_summary_stats(): array {
		global $wpdb;
		$table = self::orders_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_fen), 0) AS total_fen FROM {$table} WHERE status = 'paid' AND is_visible = 1", ARRAY_A );
		$cnt = isset( $row['cnt'] ) ? (int) $row['cnt'] : 0;
		$fen = isset( $row['total_fen'] ) ? (int) $row['total_fen'] : 0;
		return array(
			'count'        => $cnt,
			'total_fen'    => $fen,
			'total_amount' => number_format( $fen / 100, 2, '.', ',' ),
		);
	}

	/**
	 * Fetch orders for admin table.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_admin_orders( string $status = '', int $limit = 100 ): array {
		global $wpdb;
		$table = self::orders_table();
		$limit = max( 1, min( 500, $limit ) );

		if ( $status !== '' && in_array( $status, array( 'pending', 'paid', 'closed' ), true ) ) {
			return (array) $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d",
					$status,
					$limit
				),
				ARRAY_A
			);
		}

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}


	/**
	 * Fetch orders for CSV export (newest first).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_all_orders_for_export( string $status = '' ): array {
		global $wpdb;
		$table = self::orders_table();
		if ( in_array( $status, array( 'pending', 'paid', 'closed' ), true ) ) {
			return (array) $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT out_trade_no, display_name, user_id, is_anonymous, amount_fen, gateway, status, is_visible, message, paid_at, created_at FROM {$table} WHERE status = %s ORDER BY id DESC",
					$status
				),
				ARRAY_A
			);
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( "SELECT out_trade_no, display_name, user_id, is_anonymous, amount_fen, gateway, status, is_visible, message, paid_at, created_at FROM {$table} ORDER BY id DESC", ARRAY_A );
	}

	/**
	 * Record a security or admin audit event. Never pass plaintext secrets!
	 */
	public static function log_audit( string $event_type, string $detail ): void {
		global $wpdb;
		$wpdb->insert(
			self::audit_table(),
			array(
				'event_type' => sanitize_key( $event_type ),
				'user_id'    => get_current_user_id(),
				'client_ip'  => SL_Security_Vault::get_client_ip(),
				'detail'     => sl_safe_substr( sanitize_text_field( $detail ), 0, 500 ),
				'created_at' => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Fetch recent audit logs for admin security tab.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_audit_logs( int $limit = 50 ): array {
		global $wpdb;
		$table = self::audit_table();
		$limit = max( 1, min( 200, $limit ) );
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}
}
