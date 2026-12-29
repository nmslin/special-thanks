<?php
/**
 * WordPress Admin UI for Sponsor Ledger.
 * Tabs: 致谢记录 / 支付与安全保险库 / 页面与金额 / 安全审计日志
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SL_Admin {

	const MENU_SLUG = 'sponsor-ledger';

	public static function register_hooks(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_sl_save_public', array( __CLASS__, 'handle_save_public' ) );
		add_action( 'admin_post_sl_save_vault', array( __CLASS__, 'handle_save_vault' ) );
		add_action( 'admin_post_sl_toggle_lock', array( __CLASS__, 'handle_toggle_lock' ) );
		add_action( 'admin_post_sl_toggle_visibility', array( __CLASS__, 'handle_toggle_visibility' ) );
		add_action( 'admin_post_sl_create_page', array( __CLASS__, 'handle_create_page' ) );
		add_action( 'admin_post_sl_add_manual', array( __CLASS__, 'handle_add_manual' ) );
		add_action( 'admin_post_sl_delete_order', array( __CLASS__, 'handle_delete_order' ) );
		add_action( 'admin_post_sl_bulk_orders', array( __CLASS__, 'handle_bulk_orders' ) );
		add_action( 'admin_post_sl_import_csv', array( __CLASS__, 'handle_import_csv' ) );
		add_action( 'admin_post_sl_import_template', array( __CLASS__, 'handle_import_template' ) );
		add_action( 'admin_post_sl_export_csv', array( __CLASS__, 'handle_export_csv' ) );
	}

	public static function add_menu(): void {
		add_menu_page(
			'特别鸣谢',
			'特别鸣谢',
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-heart',
			58
		);
	}

	public static function enqueue_assets( string $hook ): void {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'sl-admin', SL_PLUGIN_URL . 'assets/css/admin.css', array(), SL_VERSION );
		wp_enqueue_script( 'sl-admin', SL_PLUGIN_URL . 'assets/js/admin.js', array(), SL_VERSION, true );
	}

	public static function handle_save_public(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_save_public_action' );

		$raw_presets = isset( $_POST['amount_presets'] ) ? sanitize_text_field( wp_unslash( $_POST['amount_presets'] ) ) : '10,28,66,128';
		$parts = preg_split( '/[,，\s]+/', $raw_presets );
		$presets = array();
		foreach ( (array) $parts as $p ) {
			$num = round( (float) $p, 2 );
			if ( $num >= 0.01 && $num <= 100000 ) {
				$presets[] = $num;
			}
		}
		if ( empty( $presets ) ) {
			$presets = array( 10, 28, 66, 128 );
		}

		$settings = array(
			'page_title'          => sanitize_text_field( wp_unslash( $_POST['page_title'] ?? '支持我们' ) ),
			'page_subtitle'       => sanitize_textarea_field( wp_unslash( $_POST['page_subtitle'] ?? '' ) ),
			'thank_you_note'      => sanitize_textarea_field( wp_unslash( $_POST['thank_you_note'] ?? '' ) ),
			'amount_presets'      => array_slice( $presets, 0, 8 ),
			'min_amount'          => max( 0.01, (float) ( $_POST['min_amount'] ?? 1 ) ),
			'max_amount'          => max( 1, (float) ( $_POST['max_amount'] ?? 10000 ) ),
			'order_subject'       => sanitize_text_field( wp_unslash( $_POST['order_subject'] ?? '站点支持与打赏' ) ),
			'delete_on_uninstall' => ! empty( $_POST['delete_on_uninstall'] ) ? 1 : 0,
		);

		update_option( SL_Security_Vault::OPTION_PUBLIC, $settings, false );
		SL_DB::log_audit( 'public_settings_updated', '管理员更新了页面文案与金额档位设置。' );

		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'display', 'sl_msg' => 'saved' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_save_vault(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_save_vault_action' );

		$meta = SL_Security_Vault::get_meta();
		if ( ! empty( $meta['config_locked'] ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'vault', 'sl_err' => 'locked' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Require admin password re-verification before modifying payment credentials.
		$admin_pwd = isset( $_POST['admin_password'] ) ? (string) wp_unslash( $_POST['admin_password'] ) : '';
		$user = wp_get_current_user();
		if ( $admin_pwd === '' || ! wp_check_password( $admin_pwd, $user->user_pass, $user->ID ) ) {
			SL_DB::log_audit( 'vault_pwd_failed', '尝试修改支付 API 凭据时管理员密码校验失败。' );
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'vault', 'sl_err' => 'bad_pwd' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		$fields = array(
			'alipay_enabled'           => ! empty( $_POST['alipay_enabled'] ) ? 1 : 0,
			'alipay_sandbox'           => ! empty( $_POST['alipay_sandbox'] ) ? 1 : 0,
			'alipay_app_id'            => wp_unslash( $_POST['alipay_app_id'] ?? '' ),
			'alipay_private_key'       => wp_unslash( $_POST['alipay_private_key'] ?? '' ),
			'alipay_public_key'        => wp_unslash( $_POST['alipay_public_key'] ?? '' ),
			'xiaodou_enabled'          => ! empty( $_POST['xiaodou_enabled'] ) ? 1 : 0,
			'xiaodou_mode'             => wp_unslash( $_POST['xiaodou_mode'] ?? 'epay' ),
			'xiaodou_channel_type'     => wp_unslash( $_POST['xiaodou_channel_type'] ?? 'all' ),
			'xiaodou_gateway_url'      => wp_unslash( $_POST['xiaodou_gateway_url'] ?? '' ),
			'xiaodou_pid'              => wp_unslash( $_POST['xiaodou_pid'] ?? '' ),
			'xiaodou_key'              => wp_unslash( $_POST['xiaodou_key'] ?? '' ),
			'xiaodou_app_id'           => wp_unslash( $_POST['xiaodou_app_id'] ?? '' ),
			'xiaodou_kid'              => wp_unslash( $_POST['xiaodou_kid'] ?? '' ),
			'xiaodou_merchant_privkey' => wp_unslash( $_POST['xiaodou_merchant_privkey'] ?? '' ),
			'xiaodou_platform_pubkey'  => wp_unslash( $_POST['xiaodou_platform_pubkey'] ?? '' ),
			'yifut_enabled'            => ! empty( $_POST['yifut_enabled'] ) ? 1 : 0,
			'yifut_mode'               => wp_unslash( $_POST['yifut_mode'] ?? 'v2' ),
			'yifut_channel_type'       => wp_unslash( $_POST['yifut_channel_type'] ?? 'all' ),
			'yifut_gateway_url'        => wp_unslash( $_POST['yifut_gateway_url'] ?? 'https://www.yifut.com' ),
			'yifut_pid'                => wp_unslash( $_POST['yifut_pid'] ?? '' ),
			'yifut_key'                => wp_unslash( $_POST['yifut_key'] ?? '' ),
			'yifut_merchant_privkey'   => wp_unslash( $_POST['yifut_merchant_privkey'] ?? '' ),
			'yifut_platform_pubkey'    => wp_unslash( $_POST['yifut_platform_pubkey'] ?? '' ),
		);

		$res = SL_Security_Vault::save_credentials( $fields );
		$param = ! empty( $res['ok'] ) ? 'sl_msg=vault_saved' : 'sl_err=vault_fail';

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=vault&' . $param ) );
		exit;
	}

	public static function handle_toggle_lock(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_toggle_lock_action' );

		$target_lock = ! empty( $_POST['lock'] );
		if ( ! $target_lock ) {
			$admin_pwd = isset( $_POST['admin_password'] ) ? (string) wp_unslash( $_POST['admin_password'] ) : '';
			$user = wp_get_current_user();
			if ( $admin_pwd === '' || ! wp_check_password( $admin_pwd, $user->user_pass, $user->ID ) ) {
				SL_DB::log_audit( 'vault_unlock_failed', '尝试解锁保险库时管理员密码验证失败。' );
				wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'vault', 'sl_err' => 'bad_pwd' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		SL_Security_Vault::set_config_lock( $target_lock );
		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'vault', 'sl_msg' => $target_lock ? 'locked' : 'unlocked' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_toggle_visibility(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_toggle_visibility_action' );

		$id      = absint( $_POST['order_id'] ?? 0 );
		$visible = ! empty( $_POST['visible'] );
		if ( $id > 0 ) {
			SL_DB::set_order_visibility( $id, $visible );
			SL_DB::log_audit( 'order_visibility', '订单 ID ' . $id . ' 前台展示改为：' . ( $visible ? '显示' : '隐藏' ) );
		}

		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_msg' => 'updated' ), admin_url( 'admin.php' ) ) );
		exit;
	}


	public static function handle_add_manual(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_add_manual_action' );

		$amount_raw = isset( $_POST['manual_amount'] ) ? (float) wp_unslash( $_POST['manual_amount'] ) : 0.0;
		$amount_fen = (int) round( $amount_raw * 100 );
		if ( $amount_fen < 1 ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_err' => 'manual_amount' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		$is_anon = ! empty( $_POST['manual_anonymous'] );
		$user_ref = sanitize_text_field( trim( (string) wp_unslash( $_POST['manual_user_ref'] ?? '' ) ) );
		$user_id  = 0;
		$nick     = sl_safe_substr( sanitize_text_field( trim( (string) wp_unslash( $_POST['manual_name'] ?? '' ) ) ), 0, 24 );

		if ( $user_ref !== '' ) {
			$u = null;
			if ( ctype_digit( $user_ref ) ) {
				$u = get_user_by( 'id', (int) $user_ref );
			} elseif ( is_email( $user_ref ) ) {
				$u = get_user_by( 'email', $user_ref );
			} else {
				$u = get_user_by( 'login', $user_ref );
			}
			if ( $u ) {
				$user_id = (int) $u->ID;
				if ( $nick === '' && ! $is_anon ) {
					$nick = $u->display_name ? $u->display_name : $u->user_login;
				}
			}
		}

		if ( $nick === '' ) {
			$nick = '匿名支持者';
		}

		$gw = 'manual_other';

		$date_raw = trim( sanitize_text_field( (string) wp_unslash( $_POST['manual_paid_at'] ?? '' ) ) );
		$paid_at  = current_time( 'mysql' );
		if ( $date_raw !== '' ) {
			$norm = str_replace( 'T', ' ', $date_raw );
			if ( strlen( $norm ) === 16 ) {
				$norm .= ':00';
			}
			if ( strtotime( $norm ) !== false ) {
				$paid_at = gmdate( 'Y-m-d H:i:s', strtotime( $norm ) );
			}
		}

		$msg = sl_safe_substr( sanitize_text_field( trim( (string) wp_unslash( $_POST['manual_message'] ?? '' ) ) ), 0, 120 );

		$ok = SL_DB::add_manual_order(
			array(
				'user_id'      => $user_id,
				'display_name' => $nick,
				'is_anonymous' => $is_anon ? 1 : 0,
				'amount_fen'   => $amount_fen,
				'gateway'      => $gw,
				'message'      => $msg,
				'paid_at'      => $paid_at,
			)
		);

		if ( $ok ) {
			SL_DB::log_audit( 'manual_record_added', sprintf( '手动添加致谢记录：%s / ¥%.2f / 绑定用户ID=%d', $nick, $amount_fen / 100, $user_id ) );
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_msg' => 'manual_added' ), admin_url( 'admin.php' ) ) );
		} else {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_err' => 'manual_fail' ), admin_url( 'admin.php' ) ) );
		}
		exit;
	}

	public static function handle_delete_order(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_delete_order_action' );

		$id = absint( $_POST['order_id'] ?? 0 );
		if ( $id > 0 && SL_DB::delete_order( $id ) ) {
			SL_DB::log_audit( 'order_deleted', '管理员删除了致谢记录 ID ' . $id );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_msg' => 'manual_deleted' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_bulk_orders(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_bulk_orders_action' );

		$bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$raw_ids     = isset( $_POST['order_ids'] ) && is_array( $_POST['order_ids'] ) ? wp_unslash( $_POST['order_ids'] ) : array();
		$ids         = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );

		if ( empty( $ids ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_err' => 'bulk_empty' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		if ( 'hide' === $bulk_action ) {
			$cnt = SL_DB::bulk_set_visibility( $ids, false );
			SL_DB::log_audit( 'orders_bulk_hidden', sprintf( '管理员批量隐藏了 %d 条致谢记录。', $cnt ) );
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_msg' => 'bulk_hidden', 'sl_cnt' => $cnt ), admin_url( 'admin.php' ) ) );
		} elseif ( 'show' === $bulk_action ) {
			$cnt = SL_DB::bulk_set_visibility( $ids, true );
			SL_DB::log_audit( 'orders_bulk_shown', sprintf( '管理员批量显示了 %d 条致谢记录。', $cnt ) );
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_msg' => 'bulk_shown', 'sl_cnt' => $cnt ), admin_url( 'admin.php' ) ) );
		} elseif ( 'delete' === $bulk_action ) {
			$cnt = SL_DB::bulk_delete_orders( $ids );
			SL_DB::log_audit( 'orders_bulk_deleted', sprintf( '管理员批量删除了 %d 条致谢记录。', $cnt ) );
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_msg' => 'bulk_deleted', 'sl_cnt' => $cnt ), admin_url( 'admin.php' ) ) );
		} else {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders' ), admin_url( 'admin.php' ) ) );
		}
		exit;
	}

	/**
	 * Format an array of scalar values into a single RFC-4180 CSV line (no filesystem handle needed).
	 *
	 * @param array<int, string|int|float> $fields
	 */
	private static function format_csv_row( array $fields ): string {
		$escaped = array();
		foreach ( $fields as $f ) {
			$val = (string) $f;
			if ( preg_match( '/[",\r\n]/', $val ) ) {
				$val = '"' . str_replace( '"', '""', $val ) . '"';
			}
			$escaped[] = $val;
		}
		return implode( ',', $escaped ) . "\r\n";
	}

	public static function handle_import_template(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_import_template_action' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wp-thanks-import-template.csv"' );

		$csv  = "\xEF\xBB\xBF";
		$csv .= self::format_csv_row( array( '支持者昵称', '金额(元)', '绑定用户(ID/登录名/邮箱)', '是否匿名', '留言', '支付时间', '支付状态', '前台展示' ) );
		$csv .= self::format_csv_row( array( '热心读者', '66.00', '', '否', '感谢持续更新！', current_time( 'Y-m-d H:i:s' ), '已支付', '显示' ) );
		$csv .= self::format_csv_row( array( '', '28.00', '', '是', '支持一下', current_time( 'Y-m-d H:i:s' ), '已支付', '显示' ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $csv;
		exit;
	}

	public static function handle_import_csv(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_import_csv_action' );

		if ( empty( $_FILES['import_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['import_file']['tmp_name'] ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_err' => 'import_empty' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		$tmp_path = (string) $_FILES['import_file']['tmp_name'];
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		$raw = $wp_filesystem ? (string) $wp_filesystem->get_contents( $tmp_path ) : '';
		if ( trim( $raw ) === '' ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_err' => 'import_empty' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Strip UTF-8 BOM if present, and convert GB18030/GBK ANSI CSV files to UTF-8.
		if ( strncmp( $raw, "\xEF\xBB\xBF", 3 ) === 0 ) {
			$raw = substr( $raw, 3 );
		} elseif ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $raw, 'UTF-8' ) && function_exists( 'mb_convert_encoding' ) ) {
			$converted = @mb_convert_encoding( $raw, 'UTF-8', 'GB18030,GBK,GB2312' );
			if ( is_string( $converted ) && $converted !== '' ) {
				$raw = $converted;
			}
		}

		$lines = preg_split( '/\r\n|\r|\n/', $raw );
		if ( ! is_array( $lines ) || empty( $lines ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_err' => 'import_empty' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		$header_line = (string) array_shift( $lines );
		$header      = str_getcsv( $header_line );
		if ( ! is_array( $header ) || empty( $header ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_err' => 'import_empty' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Map flexible column headers (supports both our export CSV and the import template).
		$col_map = array();
		foreach ( $header as $idx => $col_name ) {
			$name = trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $col_name ) );
			if ( in_array( $name, array( '支持者昵称', '支持者', '昵称', 'nickname', 'display_name' ), true ) ) {
				$col_map['name'] = $idx;
			} elseif ( in_array( $name, array( '金额(元)', '金额', 'amount' ), true ) ) {
				$col_map['amount'] = $idx;
			} elseif ( in_array( $name, array( '绑定用户ID', '绑定用户(ID/登录名/邮箱)', '绑定用户', '用户ID', 'user_id', 'user' ), true ) ) {
				$col_map['user'] = $idx;
			} elseif ( in_array( $name, array( '是否匿名', '匿名', 'is_anonymous' ), true ) ) {
				$col_map['anon'] = $idx;
			} elseif ( in_array( $name, array( '留言', '留言寄语', 'message' ), true ) ) {
				$col_map['message'] = $idx;
			} elseif ( in_array( $name, array( '支付时间', '赞赏时间', '时间', 'paid_at' ), true ) ) {
				$col_map['paid_at'] = $idx;
			} elseif ( in_array( $name, array( '支付状态', '状态', 'status' ), true ) ) {
				$col_map['status'] = $idx;
			} elseif ( in_array( $name, array( '前台展示', '展示', 'is_visible' ), true ) ) {
				$col_map['visible'] = $idx;
			} elseif ( in_array( $name, array( '订单号', '单号', 'out_trade_no' ), true ) ) {
				$col_map['order_no'] = $idx;
			}
		}

		if ( ! isset( $col_map['amount'] ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'orders', 'sl_err' => 'import_no_amount' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		$imported = 0;
		$skipped  = 0;
		$max_rows = 1000;

		foreach ( $lines as $csv_line ) {
			if ( ( $imported + $skipped ) >= $max_rows ) {
				break;
			}
			if ( trim( (string) $csv_line ) === '' ) {
				continue;
			}
			$row = str_getcsv( (string) $csv_line );
			if ( ! is_array( $row ) || empty( array_filter( $row, static function ( $c ) { return trim( (string) $c ) !== ''; } ) ) ) {
				continue;
			}

			$raw_amt    = ltrim( trim( (string) ( $row[ $col_map['amount'] ] ?? '' ) ), "¥￥' " );
			$amount_fen = (int) round( ( (float) $raw_amt ) * 100 );
			if ( $amount_fen < 1 ) {
				$skipped++;
				continue;
			}

			$nick_raw = isset( $col_map['name'] ) ? ltrim( trim( (string) ( $row[ $col_map['name'] ] ?? '' ) ), "'" ) : '';
			$nick     = sl_safe_substr( sanitize_text_field( $nick_raw ), 0, 24 );

			$anon_val = isset( $col_map['anon'] ) ? strtolower( trim( (string) ( $row[ $col_map['anon'] ] ?? '' ) ) ) : '';
			$is_anon  = in_array( $anon_val, array( '是', '1', 'true', 'yes', '匿名' ), true );

			$user_ref = isset( $col_map['user'] ) ? ltrim( trim( (string) ( $row[ $col_map['user'] ] ?? '' ) ), "'" ) : '';
			$user_id  = 0;
			if ( $user_ref !== '' && $user_ref !== '0' ) {
				$u = null;
				if ( ctype_digit( $user_ref ) ) {
					$u = get_user_by( 'id', (int) $user_ref );
				} elseif ( is_email( $user_ref ) ) {
					$u = get_user_by( 'email', $user_ref );
				} else {
					$u = get_user_by( 'login', $user_ref );
				}
				if ( $u ) {
					$user_id = (int) $u->ID;
					if ( $nick === '' && ! $is_anon ) {
						$nick = $u->display_name ? $u->display_name : $u->user_login;
					}
				}
			}

			if ( $nick === '' ) {
				$nick = '匿名支持者';
				if ( $user_id <= 0 ) {
					$is_anon = true;
				}
			}

			$msg_raw = isset( $col_map['message'] ) ? ltrim( trim( (string) ( $row[ $col_map['message'] ] ?? '' ) ), "'" ) : '';
			$msg     = sl_safe_substr( sanitize_text_field( $msg_raw ), 0, 120 );

			$date_raw = isset( $col_map['paid_at'] ) ? trim( (string) ( $row[ $col_map['paid_at'] ] ?? '' ) ) : '';
			$paid_at  = current_time( 'mysql' );
			if ( $date_raw !== '' ) {
				$ts = strtotime( str_replace( 'T', ' ', $date_raw ) );
				if ( false !== $ts ) {
					$paid_at = gmdate( 'Y-m-d H:i:s', $ts );
				}
			}

			$status_val = isset( $col_map['status'] ) ? strtolower( trim( (string) ( $row[ $col_map['status'] ] ?? '' ) ) ) : '';
			$status     = in_array( $status_val, array( '待支付', 'pending' ), true ) ? 'pending' : 'paid';

			$vis_val    = isset( $col_map['visible'] ) ? strtolower( trim( (string) ( $row[ $col_map['visible'] ] ?? '' ) ) ) : '';
			$is_visible = in_array( $vis_val, array( '隐藏', '0', 'false', 'no' ), true ) ? 0 : 1;

			// Imported records always use channel 'manual_other' (displayed as 其他) and a unique IMPORT prefix.
			$out_trade_no = 'IMPORT' . gmdate( 'YmdHis' ) . strtoupper( bin2hex( random_bytes( 4 ) ) );

			$ok = SL_DB::add_manual_order(
				array(
					'out_trade_no'       => $out_trade_no,
					'gateway'            => 'manual_other',
					'gateway_trade_no'   => 'import',
					'config_fingerprint' => 'IMPORT',
					'user_id'            => $user_id,
					'display_name'       => $nick,
					'is_anonymous'       => $is_anon ? 1 : 0,
					'amount_fen'         => $amount_fen,
					'status'             => $status,
					'is_visible'         => $is_visible,
					'message'            => $msg,
					'paid_at'            => $paid_at,
				)
			);

			if ( $ok ) {
				$imported++;
			} else {
				$skipped++;
			}
		}

		SL_DB::log_audit( 'orders_imported', sprintf( '管理员通过 CSV 导入了 %d 条致谢记录（跳过 %d 条）。', $imported, $skipped ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::MENU_SLUG,
					'tab'    => 'orders',
					'sl_msg' => 'imported',
					'sl_cnt' => $imported,
					'sl_skp' => $skipped,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}


	public static function handle_export_csv(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_export_csv_action' );

		$status = isset( $_POST['export_status'] ) ? sanitize_key( wp_unslash( $_POST['export_status'] ) ) : '';
		$rows   = SL_DB::get_all_orders_for_export( $status );

		SL_DB::log_audit( 'orders_exported', sprintf( '管理员导出了 %d 条致谢记录（筛选：%s）', count( $rows ), $status ?: 'all' ) );

		$filename = 'sponsor-ledger-' . gmdate( 'Ymd-His' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$safe_cell = static function ( $val ): string {
			$str = (string) $val;
			if ( $str !== '' && in_array( $str[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
				return "'" . $str;
			}
			return $str;
		};

		// UTF-8 BOM for Microsoft Excel compatibility.
		$csv  = "\xEF\xBB\xBF";
		$csv .= self::format_csv_row( array( '订单号', '支持者昵称', '绑定用户ID', '是否匿名', '金额(元)', '渠道', '支付状态', '前台展示', '留言', '支付时间', '创建时间' ) );

		foreach ( $rows as $r ) {
			$gw = (string) ( $r['gateway'] ?? '' );
			if ( 'manual_other' === $gw ) {
				$gw_label = '其他';
			} elseif ( 'alipay_f2f' === $gw || false !== strpos( $gw, 'alipay' ) ) {
				$gw_label = '支付宝当面付';
			} elseif ( false !== strpos( $gw, 'wxpay' ) ) {
				$gw_label = '微信支付';
			} else {
				$gw_label = $gw;
			}

			$csv .= self::format_csv_row(
				array(
					$safe_cell( $r['out_trade_no'] ?? '' ),
					$safe_cell( $r['display_name'] ?? '' ),
					(int) ( $r['user_id'] ?? 0 ),
					! empty( $r['is_anonymous'] ) ? '是' : '否',
					number_format( ( (int) ( $r['amount_fen'] ?? 0 ) ) / 100, 2, '.', '' ),
					$gw_label,
					( 'paid' === ( $r['status'] ?? '' ) ) ? '已支付' : '待支付',
					! empty( $r['is_visible'] ) ? '显示' : '隐藏',
					$safe_cell( $r['message'] ?? '' ),
					(string) ( $r['paid_at'] ?? '' ),
					(string) ( $r['created_at'] ?? '' ),
				)
			);
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $csv;
		exit;
	}

	public static function handle_create_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '权限不足' );
		}
		check_admin_referer( 'sl_create_page_action' );

		$existing = get_page_by_path( 'support' );
		if ( $existing ) {
			wp_safe_redirect( get_edit_post_link( $existing->ID, 'raw' ) );
			exit;
		}

		$page_id = wp_insert_post(
			array(
				'post_title'   => '支持我们',
				'post_name'    => 'support',
				'post_content' => '[wp_sponsor_wall]',
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		);

		if ( $page_id && ! is_wp_error( $page_id ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'display', 'sl_msg' => 'page_created' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'display', 'sl_err' => 'page_fail' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'orders';
		$integrity = SL_Security_Vault::verify_integrity();
		$meta      = SL_Security_Vault::get_meta();
		$creds     = SL_Security_Vault::get_effective_credentials();
		$public    = SL_Security_Vault::get_public_settings();
		$stats     = SL_DB::get_summary_stats();
		?>
		<div class="wrap sl-admin-wrap">
			<div class="sl-admin-header">
				<div>
					<h1>特别鸣谢</h1>
					<p class="sl-admin-sub">管理特别鸣谢墙与赞赏记录，支持支付宝当面付、小豆支付、易付通、CSV 导入导出及 API 防篡改保险库。本插件由 <a href="https://www.nmsl.in" target="_blank" rel="noopener noreferrer">阴网</a> 开发制作。</p>
				</div>
				<div class="sl-security-badge <?php echo $integrity['ok'] ? 'is-ok' : 'is-alert'; ?>">
					<span class="sl-dot"></span>
					<?php echo $integrity['ok'] ? '完整性校验正常' : '安全熔断告警'; ?>
					<code><?php echo esc_html( $integrity['fingerprint'] ); ?></code>
				</div>
			</div>

			<?php self::render_notices(); ?>

			<nav class="sl-tabs">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=orders' ) ); ?>" class="<?php echo 'orders' === $tab ? 'is-active' : ''; ?>">致谢记录</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=vault' ) ); ?>" class="<?php echo 'vault' === $tab ? 'is-active' : ''; ?>">支付与安全保险库</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=display' ) ); ?>" class="<?php echo 'display' === $tab ? 'is-active' : ''; ?>">页面与金额</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=audit' ) ); ?>" class="<?php echo 'audit' === $tab ? 'is-active' : ''; ?>">安全审计日志</a>
			</nav>

			<div class="sl-admin-body">
				<?php
				if ( 'vault' === $tab ) {
					self::render_vault_tab( $creds, $meta, $integrity );
				} elseif ( 'display' === $tab ) {
					self::render_display_tab( $public );
				} elseif ( 'audit' === $tab ) {
					self::render_audit_tab();
				} else {
					self::render_orders_tab( $stats );
				}
				?>
			</div>
		</div>
		<?php
	}

	private static function render_notices(): void {
		$msg = isset( $_GET['sl_msg'] ) ? sanitize_key( wp_unslash( $_GET['sl_msg'] ) ) : '';
		$err = isset( $_GET['sl_err'] ) ? sanitize_key( wp_unslash( $_GET['sl_err'] ) ) : '';

		$cnt = isset( $_GET['sl_cnt'] ) ? absint( $_GET['sl_cnt'] ) : 0;
		$skp = isset( $_GET['sl_skp'] ) ? absint( $_GET['sl_skp'] ) : 0;

		$msgs = array(
			'saved'          => '页面设置已保存。',
			'vault_saved'    => '支付凭据已使用 AES-256-GCM 加密保存，并重新生成 HMAC 完整性封印。',
			'locked'         => '支付配置保险库已锁定，后续提交将无法修改密钥。',
			'unlocked'       => '支付配置保险库已解锁，请注意操作完成后重新锁定。',
			'updated'        => '展示状态已更新。',
			'page_created'   => '已自动创建包含 [wp_sponsor_wall] 的“支持我们”页面。',
			'manual_added'   => '已添加自定义致谢记录并实时同步到前台感谢名单。',
			'manual_deleted' => '已删除该条致谢记录。',
			'bulk_hidden'    => sprintf( '已批量隐藏 %d 条记录。', $cnt ),
			'bulk_shown'     => sprintf( '已批量显示 %d 条记录。', $cnt ),
			'bulk_deleted'   => sprintf( '已批量删除 %d 条记录。', $cnt ),
			'imported'       => $skp > 0
				? sprintf( '导入完成：成功导入 %d 条记录，跳过 %d 条无效行。', $cnt, $skp )
				: sprintf( '导入完成：成功导入 %d 条致谢记录。', $cnt ),
		);
		$errs = array(
			'locked'           => '保险库当前处于锁定状态，请先输入管理员密码解锁后再修改。',
			'bad_pwd'          => '管理员登录密码验证失败，操作已拒绝并记录至审计日志。',
			'vault_fail'       => '加密保存失败，请检查服务器 OpenSSL 扩展状态。',
			'page_fail'        => '创建页面失败，请手动新建页面并插入简码 [wp_sponsor_wall]。',
			'manual_amount'    => '请填写大于 0 的赞赏金额。',
			'manual_fail'      => '添加致谢记录失败，请检查数据库状态。',
			'bulk_empty'       => '请先勾选至少一条致谢记录。',
			'import_empty'     => '未检测到有效的 CSV 文件内容，请重新上传。',
			'import_fail'      => '读取导入文件失败，请重试。',
			'import_no_amount' => 'CSV 表头未找到「金额(元)」或「金额」列，请先下载导入模板对照。',
		);

		if ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msgs[ $msg ] ) . '</p></div>';
		}
		if ( isset( $errs[ $err ] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $errs[ $err ] ) . '</p></div>';
		}
	}

	/**
	 * @param array<string, mixed> $stats
	 */
	/**
	 * Format supporter name for the admin 致谢记录 table according to privacy/audit rules:
	 * 1. Logged-out (user_id <= 0):
	 *    (a) no custom nickname -> 匿名
	 *    (b) custom nickname    -> 匿名（自定义昵称）
	 * 2. Logged-in (user_id > 0):
	 *    - if marked anonymous  -> 登录 ID（匿名）
	 *    - otherwise            -> display_name (fallback to user_login)
	 *
	 * @param array<string, mixed>  $order
	 * @param array<int, string>    $login_cache
	 */
	private static function format_admin_supporter_name( array $order, array &$login_cache ): string {
		$uid     = (int) ( $order['user_id'] ?? 0 );
		$is_anon = ! empty( $order['is_anonymous'] );
		$nick    = trim( (string) ( $order['display_name'] ?? '' ) );

		if ( $uid > 0 ) {
			if ( ! array_key_exists( $uid, $login_cache ) ) {
				$u = get_userdata( $uid );
				$login_cache[ $uid ] = $u ? (string) $u->user_login : ( '#' . $uid );
			}
			$login_id = $login_cache[ $uid ];
			if ( $is_anon ) {
				return $login_id . '（匿名）';
			}
			return $nick !== '' ? $nick : $login_id;
		}

		// Logged-out / anonymous donation.
		if ( $nick === '' || in_array( $nick, array( '匿名支持者', '匿名' ), true ) ) {
			return '匿名';
		}
		return '匿名（' . $nick . '）';
	}

	private static function render_orders_tab( array $stats ): void {
		$orders      = SL_DB::get_admin_orders( '', 120 );
		$login_cache = array();
		?>
		<div class="sl-stats-strip">
			<div class="sl-stat-box">
				<span class="sl-stat-label">累计致谢人数</span>
				<strong class="sl-stat-num"><?php echo esc_html( (string) $stats['count'] ); ?></strong>
			</div>
			<div class="sl-stat-box">
				<span class="sl-stat-label">累计收到支持</span>
				<strong class="sl-stat-num">¥<?php echo esc_html( $stats['total_amount'] ); ?></strong>
			</div>
			<div class="sl-stat-box">
				<span class="sl-stat-label">前台嵌入简码</span>
				<code class="sl-inline-code">[wp_sponsor_wall]</code>
			</div>
		</div>

		<details class="sl-card" style="padding:14px 20px;">
			<summary style="cursor:pointer;font-size:14px;font-weight:600;color:#1b1a18;">+ 自定义添加致谢记录（导入历史赞助 / 线下打赏）</summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:14px;">
				<?php wp_nonce_field( 'sl_add_manual_action' ); ?>
				<input type="hidden" name="action" value="sl_add_manual" />
				<table class="form-table" style="margin:0;">
					<tr>
						<th>支持者昵称</th>
						<td>
							<input type="text" class="regular-text" name="manual_name" placeholder="留空则取绑定用户的昵称，或显示“匿名支持者”" />
							<label style="margin-left:12px;"><input type="checkbox" name="manual_anonymous" value="1" /> 标记为匿名</label>
						</td>
					</tr>
					<tr>
						<th>绑定网站账号（选填）</th>
						<td>
							<input type="text" class="regular-text" name="manual_user_ref" placeholder="输入用户 ID、登录名或邮箱（非匿名时自动显示网站头像）" />
						</td>
					</tr>
					<tr>
						<th>赞赏金额（元）</th>
						<td>
							<input type="number" step="0.01" min="0.01" name="manual_amount" required style="width:140px;" placeholder="例如 66.00" />
							<span class="description" style="margin-left:10px;">渠道统一标记为「其他」</span>
						</td>
					</tr>
					<tr>
						<th>赞赏时间（选填）</th>
						<td><input type="datetime-local" name="manual_paid_at" /> <span class="description">留空默认当前时间</span></td>
					</tr>
					<tr>
						<th>留言寄语（选填）</th>
						<td><input type="text" class="large-text" name="manual_message" maxlength="120" placeholder="可选填写对方的留言" /></td>
					</tr>
				</table>
				<p style="margin:12px 0 0;"><button type="submit" class="button button-primary">添加到感谢名单</button></p>
			</form>
		</details>

		<details class="sl-card" style="padding:14px 20px;">
			<summary style="cursor:pointer;font-size:14px;font-weight:600;color:#1b1a18;">↑ 批量导入致谢记录（CSV 文件）</summary>
			<div style="margin-top:14px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;align-items:center;flex-wrap:wrap;gap:10px;">
					<?php wp_nonce_field( 'sl_import_csv_action' ); ?>
					<input type="hidden" name="action" value="sl_import_csv" />
					<input type="file" name="import_file" accept=".csv,text/csv" required />
					<button type="submit" class="button button-primary">开始导入</button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
					<?php wp_nonce_field( 'sl_import_template_action' ); ?>
					<input type="hidden" name="action" value="sl_import_template" />
					<button type="submit" class="button">下载导入模板</button>
				</form>
			</div>
			<p class="description" style="margin:10px 0 0;">支持直接导入本插件导出的 CSV 或标准模板（UTF-8 / GBK 自动识别，单次最多 1000 条）。导入记录的渠道统一标记为「其他」。</p>
		</details>

		<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin:0 0 12px;">
			<form id="sl-bulk-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;align-items:center;flex-wrap:wrap;gap:8px;">
				<?php wp_nonce_field( 'sl_bulk_orders_action' ); ?>
				<input type="hidden" name="action" value="sl_bulk_orders" />
				<select name="bulk_action" id="sl-bulk-action">
					<option value="">批量操作…</option>
					<option value="hide">批量隐藏</option>
					<option value="show">批量显示</option>
					<option value="delete">批量删除</option>
				</select>
				<button type="submit" class="button" id="sl-bulk-submit">应用</button>
				<span class="description" id="sl-selected-count" style="margin:0;"></span>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;align-items:center;gap:8px;">
				<?php wp_nonce_field( 'sl_export_csv_action' ); ?>
				<input type="hidden" name="action" value="sl_export_csv" />
				<select name="export_status">
					<option value="">全部记录</option>
					<option value="paid">仅已支付</option>
					<option value="pending">仅待支付</option>
				</select>
				<button type="submit" class="button">导出 CSV</button>
			</form>
		</div>

		<table class="widefat striped sl-table">
			<thead>
				<tr>
					<th style="width:32px;text-align:center;"><input type="checkbox" id="sl-check-all" aria-label="全选" /></th>
					<th>单号</th>
					<th>支持者</th>
					<th>金额</th>
					<th>通道</th>
					<th>留言</th>
					<th>状态</th>
					<th>时间</th>
					<th>操作</th>
				</tr>
			</thead>
			<tbody>
			<?php if ( empty( $orders ) ) : ?>
				<tr><td colspan="9" style="text-align:center;color:#78716c;padding:28px;">暂无打赏记录</td></tr>
			<?php else : ?>
				<?php foreach ( $orders as $o ) : ?>
					<tr>
						<td style="text-align:center;"><input type="checkbox" name="order_ids[]" value="<?php echo esc_attr( (string) $o['id'] ); ?>" form="sl-bulk-form" class="sl-row-check" /></td>
						<td><code><?php echo esc_html( $o['out_trade_no'] ); ?></code></td>
						<td><?php echo esc_html( self::format_admin_supporter_name( $o, $login_cache ) ); ?></td>
						<td><strong>¥<?php echo esc_html( number_format( ( (int) $o['amount_fen'] ) / 100, 2 ) ); ?></strong></td>
						<td><?php echo esc_html( 'manual_other' === $o['gateway'] ? '其他' : $o['gateway'] ); ?></td>
						<td><?php echo esc_html( $o['message'] ?: '—' ); ?></td>
						<td>
							<?php if ( 'paid' === $o['status'] ) : ?>
								<span class="sl-status is-paid">已支付</span>
							<?php else : ?>
								<span class="sl-status is-pending">待支付</span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $o['paid_at'] ?: $o['created_at'] ); ?></td>
						<td style="white-space:nowrap;">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
								<?php wp_nonce_field( 'sl_toggle_visibility_action' ); ?>
								<input type="hidden" name="action" value="sl_toggle_visibility" />
								<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $o['id'] ); ?>" />
								<input type="hidden" name="visible" value="<?php echo ! empty( $o['is_visible'] ) ? '0' : '1'; ?>" />
								<button type="submit" class="button button-small"><?php echo ! empty( $o['is_visible'] ) ? '隐藏' : '显示'; ?></button>
							</form>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:4px;" onsubmit="return confirm('确定删除该条致谢记录吗？删除后不可恢复。');">
								<?php wp_nonce_field( 'sl_delete_order_action' ); ?>
								<input type="hidden" name="action" value="sl_delete_order" />
								<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $o['id'] ); ?>" />
								<button type="submit" class="button button-small" style="color:#b91c1c;border-color:#fca5a5;">删除</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * @param array<string, mixed> $creds
	 * @param array<string, mixed> $meta
	 * @param array<string, mixed> $integrity
	 */
	private static function render_vault_tab( array $creds, array $meta, array $integrity ): void {
		$locked = ! empty( $meta['config_locked'] );
		?>
		<div class="sl-card sl-security-card">
			<h3>防篡改安全状态</h3>
			<p><?php echo esc_html( $integrity['message'] ); ?></p>
			<div class="sl-lock-bar">
				<span>配置指纹：<code><?php echo esc_html( $integrity['fingerprint'] ); ?></code></span>
				<?php if ( ! empty( $meta['updated_at'] ) ) : ?>
					<span>最近修改：<?php echo esc_html( $meta['updated_at'] ); ?>（IP <?php echo esc_html( $meta['updated_ip'] ); ?>）</span>
				<?php endif; ?>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sl-lock-form">
				<?php wp_nonce_field( 'sl_toggle_lock_action' ); ?>
				<input type="hidden" name="action" value="sl_toggle_lock" />
				<?php if ( $locked ) : ?>
					<input type="hidden" name="lock" value="0" />
					<input type="password" name="admin_password" placeholder="输入当前管理员密码以解锁" required />
					<button type="submit" class="button">解锁支付配置</button>
				<?php else : ?>
					<input type="hidden" name="lock" value="1" />
					<button type="submit" class="button button-primary">立即锁定支付配置</button>
				<?php endif; ?>
			</form>

			<details class="sl-wpconfig-guide">
				<summary>推荐：使用 wp-config.php 常量锁定（最高防篡改等级，不写入数据库）</summary>
				<p>将以下常量加入站点根目录 <code>wp-config.php</code> 后，插件将强制以常量为准，数据库即使被拖库或篡改也无法把资金导流到他人账户：</p>
<pre><code>// 支付宝当面付
define('SL_ALIPAY_ENABLED', 1);
define('SL_ALIPAY_APP_ID', '你的应用AppID');
define('SL_ALIPAY_PRIVATE_KEY', '你的RSA2应用私钥');
define('SL_ALIPAY_PUBLIC_KEY', '支付宝RSA2公钥');

// 小豆支付（易支付兼容模式示例）
define('SL_XIAODOU_ENABLED', 1);
define('SL_XIAODOU_MODE', 'epay'); // 或 'openapi_v1'
define('SL_XIAODOU_GATEWAY_URL', 'https://你的小豆网关域名');
define('SL_XIAODOU_PID', '商户ID');
define('SL_XIAODOU_KEY', '商户密钥');

// 易付通（V2 RSA 模式示例）
define('SL_YIFUT_ENABLED', 1);
define('SL_YIFUT_MODE', 'v2'); // 或 'v1'（MD5）
define('SL_YIFUT_GATEWAY_URL', 'https://www.yifut.com');
define('SL_YIFUT_PID', '商户ID');
define('SL_YIFUT_MERCHANT_PRIVATE_KEY', '商户RSA私钥');
define('SL_YIFUT_PLATFORM_PUBLIC_KEY', '平台RSA公钥');</code></pre>
			</details>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sl-vault-form">
			<?php wp_nonce_field( 'sl_save_vault_action' ); ?>
			<input type="hidden" name="action" value="sl_save_vault" />

			<div class="sl-card">
				<h3>支付宝当面付（Alipay F2F）</h3>
				<p class="description">异步回调地址（请在支付宝开放平台或应用配置中使用）：<code><?php echo esc_html( rest_url( 'sponsor-ledger/v1/notify/alipay' ) ); ?></code></p>
				<table class="form-table">
					<tr>
						<th>启用当面付</th>
						<td>
							<label><input type="checkbox" name="alipay_enabled" value="1" <?php checked( ! empty( $creds['alipay_enabled'] ) ); ?> <?php disabled( SL_Security_Vault::is_constant_locked( 'alipay_enabled' ) || $locked ); ?> /> 开启支付宝扫码打赏</label>
							<?php self::lock_tag( 'alipay_enabled' ); ?>
						</td>
					</tr>
					<tr>
						<th>沙箱模式</th>
						<td>
							<label><input type="checkbox" name="alipay_sandbox" value="1" <?php checked( ! empty( $creds['alipay_sandbox'] ) ); ?> <?php disabled( SL_Security_Vault::is_constant_locked( 'alipay_sandbox' ) || $locked ); ?> /> 仅用于沙箱调试</label>
						</td>
					</tr>
					<tr>
						<th>App ID</th>
						<td>
							<input type="text" class="regular-text" name="alipay_app_id" value="<?php echo esc_attr( SL_Security_Vault::is_constant_locked( 'alipay_app_id' ) ? '已由 wp-config.php 锁定' : (string) $creds['alipay_app_id'] ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'alipay_app_id' ) || $locked ); ?> />
							<?php self::lock_tag( 'alipay_app_id' ); ?>
						</td>
					</tr>
					<tr>
						<th>应用私钥（RSA2）</th>
						<td>
							<textarea name="alipay_private_key" rows="4" class="large-text code" placeholder="<?php echo esc_attr( SL_Security_Vault::mask_secret( (string) $creds['alipay_private_key'] ) ?: '粘贴 RSA2 应用私钥（保存后永不回显明文，留空则保持不变）' ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'alipay_private_key' ) || $locked ); ?>></textarea>
							<?php self::lock_tag( 'alipay_private_key' ); ?>
						</td>
					</tr>
					<tr>
						<th>支付宝公钥（RSA2）</th>
						<td>
							<textarea name="alipay_public_key" rows="3" class="large-text code" placeholder="<?php echo esc_attr( SL_Security_Vault::mask_secret( (string) $creds['alipay_public_key'] ) ?: '粘贴支付宝公钥（注意不是应用公钥，留空则保持不变）' ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'alipay_public_key' ) || $locked ); ?>></textarea>
							<?php self::lock_tag( 'alipay_public_key' ); ?>
						</td>
					</tr>
				</table>
			</div>

			<div class="sl-card">
				<h3>小豆支付（Xiaodou Pay）</h3>
				<p class="description">异步通知地址：<code><?php echo esc_html( rest_url( 'sponsor-ledger/v1/notify/xiaodou' ) ); ?></code></p>
				<table class="form-table">
					<tr>
						<th>启用小豆支付</th>
						<td>
							<label><input type="checkbox" name="xiaodou_enabled" value="1" <?php checked( ! empty( $creds['xiaodou_enabled'] ) ); ?> <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_enabled' ) || $locked ); ?> /> 开启小豆支付聚合通道</label>
							<?php self::lock_tag( 'xiaodou_enabled' ); ?>
						</td>
					</tr>
					<tr>
						<th>接入模式</th>
						<td>
							<select name="xiaodou_mode" id="sl-xiaodou-mode" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_mode' ) || $locked ); ?>>
								<option value="epay" <?php selected( ( $creds['xiaodou_mode'] ?? 'epay' ), 'epay' ); ?>>易支付 / 彩虹协议兼容模式（mapi.php + MD5）</option>
								<option value="openapi_v1" <?php selected( ( $creds['xiaodou_mode'] ?? '' ), 'openapi_v1' ); ?>>小豆开放平台原生 v1 API（XD-Signature-v1 + RSA2）</option>
							</select>
							<?php self::lock_tag( 'xiaodou_mode' ); ?>
						</td>
					</tr>
					<tr>
						<th>前台展示方式</th>
						<td>
							<select name="xiaodou_channel_type" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_channel_type' ) || $locked ); ?>>
								<option value="all" <?php selected( ( $creds['xiaodou_channel_type'] ?? 'all' ), 'all' ); ?>>同时提供「微信」与「支付宝」</option>
								<option value="wxpay" <?php selected( ( $creds['xiaodou_channel_type'] ?? '' ), 'wxpay' ); ?>>仅显示「微信」</option>
								<option value="alipay" <?php selected( ( $creds['xiaodou_channel_type'] ?? '' ), 'alipay' ); ?>>仅显示「支付宝」</option>
							</select>
						</td>
					</tr>
					<tr>
						<th>网关 Base URL</th>
						<td>
							<input type="url" class="regular-text" name="xiaodou_gateway_url" placeholder="https://..." value="<?php echo esc_attr( SL_Security_Vault::is_constant_locked( 'xiaodou_gateway_url' ) ? '已由 wp-config.php 锁定' : (string) $creds['xiaodou_gateway_url'] ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_gateway_url' ) || $locked ); ?> />
							<?php self::lock_tag( 'xiaodou_gateway_url' ); ?>
						</td>
					</tr>
				</table>

				<div class="sl-xd-section" data-mode="epay">
					<table class="form-table">
						<tr>
							<th>商户 ID（pid）</th>
							<td>
								<input type="text" class="regular-text" name="xiaodou_pid" value="<?php echo esc_attr( SL_Security_Vault::is_constant_locked( 'xiaodou_pid' ) ? '已由 wp-config.php 锁定' : (string) $creds['xiaodou_pid'] ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_pid' ) || $locked ); ?> />
								<?php self::lock_tag( 'xiaodou_pid' ); ?>
							</td>
						</tr>
						<tr>
							<th>商户密钥（key）</th>
							<td>
								<input type="password" class="regular-text" name="xiaodou_key" autocomplete="new-password" placeholder="<?php echo esc_attr( SL_Security_Vault::mask_secret( (string) $creds['xiaodou_key'] ) ?: '输入商户密钥（留空则保持不变）' ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_key' ) || $locked ); ?> />
								<?php self::lock_tag( 'xiaodou_key' ); ?>
							</td>
						</tr>
					</table>
				</div>

				<div class="sl-xd-section" data-mode="openapi_v1" style="display:none;">
					<table class="form-table">
						<tr>
							<th>开放平台 App ID</th>
							<td><input type="text" class="regular-text" name="xiaodou_app_id" value="<?php echo esc_attr( SL_Security_Vault::is_constant_locked( 'xiaodou_app_id' ) ? '已由 wp-config.php 锁定' : (string) $creds['xiaodou_app_id'] ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_app_id' ) || $locked ); ?> /></td>
						</tr>
						<tr>
							<th>Key ID（kid）</th>
							<td><input type="text" class="regular-text" name="xiaodou_kid" value="<?php echo esc_attr( SL_Security_Vault::is_constant_locked( 'xiaodou_kid' ) ? '已由 wp-config.php 锁定' : (string) $creds['xiaodou_kid'] ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_kid' ) || $locked ); ?> /></td>
						</tr>
						<tr>
							<th>商家 RSA2 私钥</th>
							<td><textarea name="xiaodou_merchant_privkey" rows="4" class="large-text code" placeholder="<?php echo esc_attr( SL_Security_Vault::mask_secret( (string) $creds['xiaodou_merchant_privkey'] ) ?: '粘贴商家 RSA2 私钥（留空保持不变）' ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_merchant_privkey' ) || $locked ); ?>></textarea></td>
						</tr>
						<tr>
							<th>小豆平台 RSA2 公钥</th>
							<td><textarea name="xiaodou_platform_pubkey" rows="3" class="large-text code" placeholder="<?php echo esc_attr( SL_Security_Vault::mask_secret( (string) $creds['xiaodou_platform_pubkey'] ) ?: '粘贴小豆平台公钥（用于验签 webhook，留空保持不变）' ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'xiaodou_platform_pubkey' ) || $locked ); ?>></textarea></td>
						</tr>
					</table>
				</div>
			</div>

			<div class="sl-card">
				<h3>易付通（yifut.com）</h3>
				<p class="description">异步通知地址：<code><?php echo esc_html( rest_url( 'sponsor-ledger/v1/notify/yifut' ) ); ?></code> · 开发文档：<code>https://www.yifut.com/doc</code></p>
				<table class="form-table">
					<tr>
						<th>启用易付通</th>
						<td>
							<label><input type="checkbox" name="yifut_enabled" value="1" <?php checked( ! empty( $creds['yifut_enabled'] ) ); ?> <?php disabled( SL_Security_Vault::is_constant_locked( 'yifut_enabled' ) || $locked ); ?> /> 开启易付通聚合通道</label>
							<?php self::lock_tag( 'yifut_enabled' ); ?>
						</td>
					</tr>
					<tr>
						<th>接口版本</th>
						<td>
							<select name="yifut_mode" id="sl-yifut-mode" <?php disabled( SL_Security_Vault::is_constant_locked( 'yifut_mode' ) || $locked ); ?>>
								<option value="v2" <?php selected( ( $creds['yifut_mode'] ?? 'v2' ), 'v2' ); ?>>V2 接口（推荐：SHA256WithRSA）</option>
								<option value="v1" <?php selected( ( $creds['yifut_mode'] ?? '' ), 'v1' ); ?>>V1 旧版兼容（mapi.php + MD5）</option>
							</select>
							<?php self::lock_tag( 'yifut_mode' ); ?>
						</td>
					</tr>
					<tr>
						<th>前台展示方式</th>
						<td>
							<select name="yifut_channel_type" <?php disabled( SL_Security_Vault::is_constant_locked( 'yifut_channel_type' ) || $locked ); ?>>
								<option value="all" <?php selected( ( $creds['yifut_channel_type'] ?? 'all' ), 'all' ); ?>>同时提供「微信」与「支付宝」</option>
								<option value="wxpay" <?php selected( ( $creds['yifut_channel_type'] ?? '' ), 'wxpay' ); ?>>仅显示「微信」</option>
								<option value="alipay" <?php selected( ( $creds['yifut_channel_type'] ?? '' ), 'alipay' ); ?>>仅显示「支付宝」</option>
							</select>
						</td>
					</tr>
					<tr>
						<th>网关地址</th>
						<td>
							<input type="url" class="regular-text" name="yifut_gateway_url" placeholder="https://www.yifut.com" value="<?php echo esc_attr( SL_Security_Vault::is_constant_locked( 'yifut_gateway_url' ) ? '已由 wp-config.php 锁定' : (string) ( $creds['yifut_gateway_url'] ?: 'https://www.yifut.com' ) ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'yifut_gateway_url' ) || $locked ); ?> />
							<?php self::lock_tag( 'yifut_gateway_url' ); ?>
						</td>
					</tr>
					<tr>
						<th>商户 ID（pid）</th>
						<td>
							<input type="text" class="regular-text" name="yifut_pid" value="<?php echo esc_attr( SL_Security_Vault::is_constant_locked( 'yifut_pid' ) ? '已由 wp-config.php 锁定' : (string) $creds['yifut_pid'] ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'yifut_pid' ) || $locked ); ?> />
							<?php self::lock_tag( 'yifut_pid' ); ?>
						</td>
					</tr>
				</table>

				<div class="sl-yf-section" data-mode="v2">
					<table class="form-table">
						<tr>
							<th>商户私钥（RSA）</th>
							<td>
								<textarea name="yifut_merchant_privkey" rows="4" class="large-text code" placeholder="<?php echo esc_attr( SL_Security_Vault::mask_secret( (string) $creds['yifut_merchant_privkey'] ) ?: '在易付通后台「个人资料 → API信息」生成并粘贴商户私钥（留空保持不变）' ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'yifut_merchant_privkey' ) || $locked ); ?>></textarea>
								<?php self::lock_tag( 'yifut_merchant_privkey' ); ?>
							</td>
						</tr>
						<tr>
							<th>平台公钥（RSA）</th>
							<td>
								<textarea name="yifut_platform_pubkey" rows="3" class="large-text code" placeholder="<?php echo esc_attr( SL_Security_Vault::mask_secret( (string) $creds['yifut_platform_pubkey'] ) ?: '粘贴易付通平台公钥，用于响应与回调验签（留空保持不变）' ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'yifut_platform_pubkey' ) || $locked ); ?>></textarea>
								<?php self::lock_tag( 'yifut_platform_pubkey' ); ?>
							</td>
						</tr>
					</table>
				</div>

				<div class="sl-yf-section" data-mode="v1" style="display:none;">
					<table class="form-table">
						<tr>
							<th>商户密钥（MD5 key）</th>
							<td>
								<input type="password" class="regular-text" name="yifut_key" autocomplete="new-password" placeholder="<?php echo esc_attr( SL_Security_Vault::mask_secret( (string) $creds['yifut_key'] ) ?: '输入易付通 V1 商户密钥（留空保持不变）' ); ?>" <?php disabled( SL_Security_Vault::is_constant_locked( 'yifut_key' ) || $locked ); ?> />
								<?php self::lock_tag( 'yifut_key' ); ?>
							</td>
						</tr>
					</table>
				</div>
			</div>

			<?php if ( ! $locked ) : ?>
				<div class="sl-card sl-save-bar">
					<label for="sl-admin-pwd"><strong>二次安全验证：</strong>请输入当前管理员 WordPress 登录密码以保存修改</label>
					<div class="sl-save-row">
						<input id="sl-admin-pwd" type="password" name="admin_password" placeholder="管理员登录密码" required />
						<button type="submit" class="button button-primary">加密并封印保存</button>
					</div>
				</div>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * @param array<string, mixed> $public
	 */
	private static function render_display_tab( array $public ): void {
		$presets_str = implode( ', ', (array) ( $public['amount_presets'] ?? array( 10, 28, 66, 128 ) ) );
		?>
		<div class="sl-card">
			<h3>快速部署打赏页面</h3>
			<p class="description">在任意页面或文章中插入简码 <code>[wp_sponsor_wall]</code> 即可展示完整打赏与致谢录，或点击下方按钮一键创建独立页面。</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px;">
				<?php wp_nonce_field( 'sl_create_page_action' ); ?>
				<input type="hidden" name="action" value="sl_create_page" />
				<button type="submit" class="button">一键创建“支持我们”页面 (/support)</button>
			</form>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sl-card">
			<?php wp_nonce_field( 'sl_save_public_action' ); ?>
			<input type="hidden" name="action" value="sl_save_public" />
			<h3>页面文案与金额档位</h3>
			<table class="form-table">
				<tr>
					<th>页面主标题</th>
					<td><input type="text" class="regular-text" name="page_title" value="<?php echo esc_attr( (string) $public['page_title'] ); ?>" /></td>
				</tr>
				<tr>
					<th>副标题 / 说明</th>
					<td><textarea name="page_subtitle" rows="3" class="large-text"><?php echo esc_textarea( (string) $public['page_subtitle'] ); ?></textarea></td>
				</tr>
				<tr>
					<th>致谢录导语</th>
					<td><textarea name="thank_you_note" rows="2" class="large-text"><?php echo esc_textarea( (string) $public['thank_you_note'] ); ?></textarea></td>
				</tr>
				<tr>
					<th>预设金额档位（元）</th>
					<td><input type="text" class="regular-text" name="amount_presets" value="<?php echo esc_attr( $presets_str ); ?>" /><p class="description">用英文逗号分隔，例如：<code>10, 28, 66, 128</code></p></td>
				</tr>
				<tr>
					<th>单笔限额（元）</th>
					<td>
						最小 <input type="number" step="0.01" min="0.01" name="min_amount" value="<?php echo esc_attr( (string) $public['min_amount'] ); ?>" style="width:100px;" />
						&nbsp;&nbsp;最大 <input type="number" step="0.01" min="1" name="max_amount" value="<?php echo esc_attr( (string) $public['max_amount'] ); ?>" style="width:120px;" />
					</td>
				</tr>
				<tr>
					<th>支付订单标题</th>
					<td><input type="text" class="regular-text" name="order_subject" value="<?php echo esc_attr( (string) $public['order_subject'] ); ?>" /></td>
				</tr>
				<tr>
					<th>卸载插件时</th>
					<td><label><input type="checkbox" name="delete_on_uninstall" value="1" <?php checked( ! empty( $public['delete_on_uninstall'] ) ); ?> /> 同时删除所有打赏记录与安全配置（默认保留数据）</label></td>
				</tr>
			</table>
			<p class="submit"><button type="submit" class="button button-primary">保存页面设置</button></p>
		</form>
		<?php
	}

	private static function render_audit_tab(): void {
		$logs = SL_DB::get_audit_logs( 80 );
		?>
		<table class="widefat striped sl-table">
			<thead>
				<tr>
					<th>时间</th>
					<th>事件类型</th>
					<th>操作用户 ID</th>
					<th>来源 IP</th>
					<th>详情（不含任何密钥明文）</th>
				</tr>
			</thead>
			<tbody>
			<?php if ( empty( $logs ) ) : ?>
				<tr><td colspan="5" style="text-align:center;color:#78716c;padding:28px;">暂无审计日志</td></tr>
			<?php else : ?>
				<?php foreach ( $logs as $log ) : ?>
					<tr>
						<td><?php echo esc_html( $log['created_at'] ); ?></td>
						<td><code><?php echo esc_html( $log['event_type'] ); ?></code></td>
						<td><?php echo esc_html( (string) $log['user_id'] ); ?></td>
						<td><?php echo esc_html( $log['client_ip'] ); ?></td>
						<td><?php echo esc_html( $log['detail'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function lock_tag( string $field ): void {
		if ( SL_Security_Vault::is_constant_locked( $field ) ) {
			echo ' <span class="sl-pill is-locked">wp-config 常量锁定</span>';
		}
	}
}
