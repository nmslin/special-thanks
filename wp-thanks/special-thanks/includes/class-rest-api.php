<?php
/**
 * REST API endpoints for Sponsor Ledger.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SL_REST_API {

	const NAMESPACE = 'sponsor-ledger/v1';

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		// Create donation order (public endpoint protected with nonce + rate limit).
		register_rest_route(
			self::NAMESPACE,
			'/orders',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create_order' ),
				'permission_callback' => '__return_true',
			)
		);

		// Poll order status.
		register_rest_route(
			self::NAMESPACE,
			'/orders/(?P<out_trade_no>[A-Za-z0-9_-]{8,64})/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_order_status' ),
				'permission_callback' => '__return_true',
			)
		);

		// Public sponsor wall list + stats.
		register_rest_route(
			self::NAMESPACE,
			'/supporters',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_supporters' ),
				'permission_callback' => '__return_true',
			)
		);

		// Async callback: Alipay Face-to-Face.
		register_rest_route(
			self::NAMESPACE,
			'/notify/alipay',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'notify_alipay' ),
				'permission_callback' => '__return_true',
			)
		);

		// Async callback: Xiaodou Pay (supports POST form/JSON and GET for epay compatibility).
		register_rest_route(
			self::NAMESPACE,
			'/notify/xiaodou',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'notify_xiaodou' ),
				'permission_callback' => '__return_true',
			)
		);

		// Async callback: YiFuT (易付通 yifut.com).
		register_rest_route(
			self::NAMESPACE,
			'/notify/yifut',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'notify_yifut' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * POST /sponsor-ledger/v1/orders
	 */
	public static function create_order( WP_REST_Request $request ): WP_REST_Response {
		// Verify integrity seal BEFORE accepting any payment request!
		$integrity = SL_Security_Vault::verify_integrity();
		if ( ! $integrity['ok'] ) {
			SL_DB::log_audit( 'integrity_blocked_order', $integrity['message'] );
			return new WP_REST_Response(
				array(
					'ok'      => false,
					'message' => '支付安全校验未通过，系统已自动熔断收款通道，请联系站长核查。',
				),
				503
			);
		}

		// CSRF Nonce check.
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_REST_Response(
				array( 'ok' => false, 'code' => 'invalid_nonce', 'message' => '安全校验失效（invalid_nonce），若开启了页面缓存请将打赏页排除缓存后刷新重试。' ),
				403
			);
		}

		// Basic IP rate limit (max 15 orders per minute per IP).
		$ip = SL_Security_Vault::get_client_ip();
		$rl_key = 'sl_rl_' . md5( $ip );
		$hits = (int) get_transient( $rl_key );
		if ( $hits >= 15 ) {
			return new WP_REST_Response(
				array( 'ok' => false, 'message' => '操作过于频繁，请稍后再试。' ),
				429
			);
		}
		set_transient( $rl_key, $hits + 1, MINUTE_IN_SECONDS );

		$settings = SL_Security_Vault::get_public_settings();
		$min_amt  = (float) ( $settings['min_amount'] ?? 1.00 );
		$max_amt  = (float) ( $settings['max_amount'] ?? 10000.00 );

		$params  = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}

		$amount_raw = isset( $params['amount'] ) ? (float) $params['amount'] : 0.0;
		$amount_fen = (int) round( $amount_raw * 100 );
		if ( $amount_raw < $min_amt || $amount_raw > $max_amt || $amount_fen < 1 ) {
			return new WP_REST_Response(
				array(
					'ok'      => false,
					'message' => sprintf( '打赏金额需在 ¥%.2f 至 ¥%.2f 之间。', $min_amt, $max_amt ),
				),
				400
			);
		}

		$gateway = sanitize_key( (string) ( $params['gateway'] ?? '' ) );
		$allowed = wp_list_pluck( SL_Security_Vault::get_available_gateways_for_frontend(), 'id' );
		if ( ! in_array( $gateway, $allowed, true ) ) {
			return new WP_REST_Response(
				array( 'ok' => false, 'message' => '所选支付通道暂不可用。' ),
				400
			);
		}

		// Resolve display name & anonymity.
		$is_anonymous = ! empty( $params['is_anonymous'] );
		$custom_nick  = sl_safe_substr( sanitize_text_field( trim( (string) ( $params['nickname'] ?? '' ) ) ), 0, 24 );
		$user_id      = get_current_user_id();

		if ( $is_anonymous ) {
			$display_name = $custom_nick !== '' ? $custom_nick : '匿名支持者';
		} elseif ( $user_id > 0 ) {
			$u = wp_get_current_user();
			$display_name = $u->display_name ? $u->display_name : $u->user_login;
		} else {
			$display_name = $custom_nick !== '' ? $custom_nick : '匿名支持者';
			$is_anonymous = true;
		}

		$message = sl_safe_substr( sanitize_text_field( trim( (string) ( $params['message'] ?? '' ) ) ), 0, 120 );

		// Generate collision-resistant merchant order number.
		$out_trade_no = 'SL' . gmdate( 'YmdHis' ) . strtoupper( bin2hex( random_bytes( 5 ) ) );

		$order = array(
			'out_trade_no'       => $out_trade_no,
			'gateway'            => $gateway,
			'user_id'            => $user_id,
			'display_name'       => $display_name,
			'is_anonymous'       => $is_anonymous ? 1 : 0,
			'message'            => $message,
			'amount_fen'         => $amount_fen,
			'config_fingerprint' => SL_Security_Vault::get_config_fingerprint(),
		);

		if ( ! SL_DB::create_order( $order ) ) {
			return new WP_REST_Response(
				array( 'ok' => false, 'message' => '创建订单记录失败，请重试。' ),
				500
			);
		}

		// Call the configured payment gateway strictly server-side.
		try {
			if ( 'alipay_f2f' === $gateway ) {
				$pay_res = SL_Gateway_Alipay_F2F::precreate( $order );
			} elseif ( 'yifut_alipay' === $gateway ) {
				$pay_res = SL_Gateway_Yifut::create_order( $order, 'alipay' );
			} elseif ( 'yifut_wxpay' === $gateway ) {
				$pay_res = SL_Gateway_Yifut::create_order( $order, 'wxpay' );
			} elseif ( 'xiaodou_alipay' === $gateway ) {
				$pay_res = SL_Gateway_Xiaodou::create_order( $order, 'alipay' );
			} else {
				$pay_res = SL_Gateway_Xiaodou::create_order( $order, 'wxpay' );
			}
		} catch ( Throwable $e ) {
			SL_DB::log_audit( 'gateway_exception', '通道 ' . $gateway . ' 异常：' . $e->getMessage() );
			return new WP_REST_Response(
				array(
					'ok'      => false,
					'code'    => 'gateway_exception',
					'message' => '支付接口调用异常（' . $gateway . '）：' . $e->getMessage(),
				),
				500
			);
		}

		if ( empty( $pay_res['ok'] ) ) {
			$err_msg = (string) ( $pay_res['message'] ?? '支付通道响应异常，请稍后重试。' );
			SL_DB::log_audit( 'order_gateway_failed', '订单 ' . $out_trade_no . '（' . $gateway . '）失败：' . $err_msg );
			// Use 422 instead of 502 so Cloudflare does not replace our JSON error body with an HTML 502 page.
			return new WP_REST_Response(
				array(
					'ok'      => false,
					'code'    => 'gateway_failed',
					'message' => $err_msg,
				),
				422
			);
		}

		$qr_code = (string) ( $pay_res['qr_code'] ?? '' );
		$pay_url = (string) ( $pay_res['pay_url'] ?? '' );
		SL_DB::update_order_payment_material( $out_trade_no, $qr_code, $pay_url );

		return new WP_REST_Response(
			array(
				'ok'           => true,
				'out_trade_no' => $out_trade_no,
				'gateway'      => $gateway,
				'amount'       => number_format( $amount_fen / 100, 2, '.', '' ),
				'qr_code'      => $qr_code,
				'pay_url'      => $pay_url,
				'display_name' => $display_name,
			),
			200
		);
	}

	/**
	 * GET /sponsor-ledger/v1/orders/{out_trade_no}/status
	 */
	public static function get_order_status( WP_REST_Request $request ): WP_REST_Response {
		$out_trade_no = (string) $request['out_trade_no'];
		$order = SL_DB::get_order_by_no( $out_trade_no );
		if ( ! $order ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => '订单不存在。' ), 404 );
		}

		if ( 'paid' === $order['status'] ) {
			return new WP_REST_Response(
				array(
					'ok'     => true,
					'status' => 'paid',
					'paid'   => true,
				),
				200
			);
		}

		// Active server-side verification fallback (if callback is delayed or blocked by NAT).
		if ( 'pending' === $order['status'] ) {
			if ( 'alipay_f2f' === $order['gateway'] ) {
				$check = SL_Gateway_Alipay_F2F::query( $order );
			} elseif ( strpos( (string) $order['gateway'], 'yifut_' ) === 0 ) {
				$check = SL_Gateway_Yifut::query( $order );
			} else {
				$check = SL_Gateway_Xiaodou::query( $order );
			}

			if ( ! empty( $check['ok'] ) && ! empty( $check['paid'] ) ) {
				SL_DB::mark_order_paid( $out_trade_no, (string) ( $check['trade_no'] ?? '' ) );
				return new WP_REST_Response(
					array(
						'ok'     => true,
						'status' => 'paid',
						'paid'   => true,
					),
					200
				);
			}
		}

		return new WP_REST_Response(
			array(
				'ok'     => true,
				'status' => (string) $order['status'],
				'paid'   => false,
			),
			200
		);
	}

	/**
	 * GET /sponsor-ledger/v1/supporters
	 */
	public static function get_supporters( WP_REST_Request $request ): WP_REST_Response {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = max( 1, min( 50, (int) ( $request->get_param( 'per_page' ) ?: 12 ) ) );
		$sort     = 'amount' === $request->get_param( 'sort' ) ? 'amount' : 'newest';

		$list  = SL_DB::get_paid_orders( $page, $per_page, $sort );
		$stats = SL_DB::get_summary_stats();

		return new WP_REST_Response(
			array(
				'ok'    => true,
				'stats' => $stats,
				'data'  => $list,
			),
			200
		);
	}

	/**
	 * POST /sponsor-ledger/v1/notify/alipay
	 * Must return plain text "success" or "fail".
	 */
	public static function notify_alipay( WP_REST_Request $request ): void {
		$integrity = SL_Security_Vault::verify_integrity();
		if ( ! $integrity['ok'] ) {
			SL_DB::log_audit( 'integrity_blocked_callback', '支付宝异步回调被安全熔断拦截：' . $integrity['message'] );
			status_header( 500 );
			echo 'fail';
			exit;
		}

		$post = wp_unslash( $_POST );
		$verify = SL_Gateway_Alipay_F2F::verify_notify( is_array( $post ) ? $post : array() );
		if ( empty( $verify['ok'] ) ) {
			SL_DB::log_audit( 'alipay_notify_rejected', '原因：' . ( $verify['reason'] ?? 'unknown' ) );
			status_header( 400 );
			echo 'fail';
			exit;
		}

		$order = SL_DB::get_order_by_no( (string) $verify['out_trade_no'] );
		if ( ! $order || 'alipay_f2f' !== $order['gateway'] ) {
			status_header( 404 );
			echo 'fail';
			exit;
		}

		if ( (int) $verify['amount_fen'] !== (int) $order['amount_fen'] ) {
			SL_DB::log_audit( 'alipay_notify_amount_mismatch', '订单 ' . $order['out_trade_no'] . ' 应付分=' . $order['amount_fen'] . ' 回调分=' . $verify['amount_fen'] );
			status_header( 400 );
			echo 'fail';
			exit;
		}

		SL_DB::mark_order_paid( (string) $order['out_trade_no'], (string) ( $verify['trade_no'] ?? '' ) );
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'success';
		exit;
	}

	/**
	 * GET/POST /sponsor-ledger/v1/notify/xiaodou
	 * Supports both 易支付 MD5 callbacks and 小豆开放平台 v1 RSA2 webhooks.
	 */
	public static function notify_xiaodou( WP_REST_Request $request ): void {
		$integrity = SL_Security_Vault::verify_integrity();
		if ( ! $integrity['ok'] ) {
			SL_DB::log_audit( 'integrity_blocked_callback', '小豆支付异步回调被安全熔断拦截：' . $integrity['message'] );
			status_header( 500 );
			echo 'fail';
			exit;
		}

		$creds = SL_Security_Vault::get_effective_credentials();
		$mode  = (string) ( $creds['xiaodou_mode'] ?? 'epay' );

		if ( 'openapi_v1' === $mode ) {
			$raw_body = $request->get_body();
			$headers  = array(
				'x-xd-signature' => (string) $request->get_header( 'x-xd-signature' ),
				'x-xd-timestamp' => (string) $request->get_header( 'x-xd-timestamp' ),
				'x-xd-event-id'  => (string) $request->get_header( 'x-xd-event-id' ),
			);
			$verify = SL_Gateway_Xiaodou::verify_openapi_webhook( $raw_body, $headers );
		} else {
			$params = array_merge(
				is_array( $_GET ) ? wp_unslash( $_GET ) : array(),
				is_array( $_POST ) ? wp_unslash( $_POST ) : array()
			);
			$verify = SL_Gateway_Xiaodou::verify_epay_notify( $params );
		}

		if ( empty( $verify['ok'] ) ) {
			SL_DB::log_audit( 'xiaodou_notify_rejected', '模式=' . $mode . ' 原因：' . ( $verify['reason'] ?? 'unknown' ) );
			status_header( 400 );
			echo 'fail';
			exit;
		}

		$order = SL_DB::get_order_by_no( (string) $verify['out_trade_no'] );
		if ( ! $order || strpos( (string) $order['gateway'], 'xiaodou_' ) !== 0 ) {
			status_header( 404 );
			echo 'fail';
			exit;
		}

		if ( (int) $verify['amount_fen'] !== (int) $order['amount_fen'] ) {
			SL_DB::log_audit( 'xiaodou_notify_amount_mismatch', '订单 ' . $order['out_trade_no'] . ' 应付分=' . $order['amount_fen'] . ' 回调分=' . $verify['amount_fen'] );
			status_header( 400 );
			echo 'fail';
			exit;
		}

		SL_DB::mark_order_paid( (string) $order['out_trade_no'], (string) ( $verify['trade_no'] ?? '' ) );
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'success';
		exit;
	}

	/**
	 * GET/POST /sponsor-ledger/v1/notify/yifut
	 * Supports both V2 SHA256WithRSA and V1 MD5 callbacks from https://www.yifut.com/
	 */
	public static function notify_yifut( WP_REST_Request $request ): void {
		$integrity = SL_Security_Vault::verify_integrity();
		if ( ! $integrity['ok'] ) {
			SL_DB::log_audit( 'integrity_blocked_callback', '易付通异步回调被安全熔断拦截：' . $integrity['message'] );
			status_header( 500 );
			echo 'fail';
			exit;
		}

		$params = array_merge(
			is_array( $_GET ) ? wp_unslash( $_GET ) : array(),
			is_array( $_POST ) ? wp_unslash( $_POST ) : array()
		);
		$verify = SL_Gateway_Yifut::verify_notify( $params );

		if ( empty( $verify['ok'] ) ) {
			SL_DB::log_audit( 'yifut_notify_rejected', '原因：' . ( $verify['reason'] ?? 'unknown' ) );
			status_header( 400 );
			echo 'fail';
			exit;
		}

		$order = SL_DB::get_order_by_no( (string) $verify['out_trade_no'] );
		if ( ! $order || strpos( (string) $order['gateway'], 'yifut_' ) !== 0 ) {
			status_header( 404 );
			echo 'fail';
			exit;
		}

		if ( (int) $verify['amount_fen'] !== (int) $order['amount_fen'] ) {
			SL_DB::log_audit( 'yifut_notify_amount_mismatch', '订单 ' . $order['out_trade_no'] . ' 应付分=' . $order['amount_fen'] . ' 回调分=' . $verify['amount_fen'] );
			status_header( 400 );
			echo 'fail';
			exit;
		}

		SL_DB::mark_order_paid( (string) $order['out_trade_no'], (string) ( $verify['trade_no'] ?? '' ) );
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'success';
		exit;
	}
}
