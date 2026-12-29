<?php
/**
 * Xiaodou Pay (小豆支付开放平台) Gateway.
 *
 * Supports two official integration modes:
 * 1. 'epay'       — 易支付/彩虹协议兼容模式 (mapi.php / api.php / MD5 signature)
 * 2. 'openapi_v1' — 原生开放平台 v1 REST 模式 (POST /api/open/v1/payments, GET status, RSA2 signature)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SL_Gateway_Xiaodou {

	/**
	 * Create payment order on Xiaodou Pay.
	 *
	 * @param array<string, mixed> $order
	 * @param string               $channel 'alipay' or 'wxpay'
	 * @return array{ok: bool, qr_code?: string, pay_url?: string, message?: string}
	 */
	public static function create_order( array $order, string $channel = 'wxpay' ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		if ( empty( $creds['xiaodou_enabled'] ) || empty( $creds['xiaodou_gateway_url'] ) ) {
			return array( 'ok' => false, 'message' => '小豆支付通道尚未启用或未配置网关地址。' );
		}

		$mode = (string) ( $creds['xiaodou_mode'] ?? 'epay' );
		if ( 'openapi_v1' === $mode ) {
			return self::create_openapi_v1( $order, $channel, $creds );
		}
		return self::create_epay( $order, $channel, $creds );
	}

	/**
	 * Query order status on Xiaodou Pay.
	 *
	 * @param array<string, mixed> $order
	 * @return array{ok: bool, paid: bool, trade_no?: string, amount_fen?: int, status?: string}
	 */
	public static function query( array $order ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		if ( empty( $creds['xiaodou_gateway_url'] ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$mode = (string) ( $creds['xiaodou_mode'] ?? 'epay' );
		if ( 'openapi_v1' === $mode ) {
			return self::query_openapi_v1( $order, $creds );
		}
		return self::query_epay( $order, $creds );
	}

	/**
	 * Mode 1: 易支付/彩虹兼容协议 (mapi.php).
	 *
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $creds
	 * @return array{ok: bool, qr_code?: string, pay_url?: string, message?: string}
	 */
	private static function create_epay( array $order, string $channel, array $creds ): array {
		$pid = trim( (string) ( $creds['xiaodou_pid'] ?? '' ) );
		$key = trim( (string) ( $creds['xiaodou_key'] ?? '' ) );
		if ( $pid === '' || $key === '' ) {
			return array( 'ok' => false, 'message' => '小豆支付（易支付兼容模式）缺少商户 ID 或商户密钥。' );
		}

		$public      = SL_Security_Vault::get_public_settings();
		$gateway_url = rtrim( (string) $creds['xiaodou_gateway_url'], '/' );
		$notify_url  = rest_url( 'sponsor-ledger/v1/notify/xiaodou' );
		$return_url  = home_url( '/' );
		$money       = number_format( ( (int) $order['amount_fen'] ) / 100, 2, '.', '' );
		$type        = ( 'alipay' === $channel ) ? 'alipay' : 'wxpay';

		$params = array(
			'pid'          => $pid,
			'type'         => $type,
			'out_trade_no' => (string) $order['out_trade_no'],
			'notify_url'   => $notify_url,
			'return_url'   => $return_url,
			'name'         => sl_safe_substr( (string) ( $public['order_subject'] ?: '站点支持与打赏' ), 0, 64 ),
			'money'        => $money,
			'clientip'     => SL_Security_Vault::get_client_ip(),
			'device'       => wp_is_mobile() ? 'mobile' : 'pc',
		);

		$params['sign']      = self::epay_sign( $params, $key );
		$params['sign_type'] = 'MD5';

		$response = wp_remote_post(
			$gateway_url . '/mapi.php',
			array(
				'timeout' => 15,
				'body'    => $params,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => '连接小豆支付网关失败：' . $response->get_error_message() );
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || (int) ( $decoded['code'] ?? 0 ) !== 1 ) {
			$msg = $decoded['msg'] ?? '下单失败';
			return array( 'ok' => false, 'message' => '小豆支付下单失败：' . sanitize_text_field( (string) $msg ) );
		}

		$qr_code = (string) ( $decoded['qrcode'] ?? '' );
		$pay_url = (string) ( $decoded['payurl'] ?? ( $decoded['urlscheme'] ?? '' ) );

		if ( $qr_code === '' && $pay_url === '' ) {
			return array( 'ok' => false, 'message' => '小豆支付未返回收款二维码或收银页地址。' );
		}

		return array(
			'ok'      => true,
			'qr_code' => $qr_code !== '' ? $qr_code : $pay_url,
			'pay_url' => $pay_url,
		);
	}

	/**
	 * Query status via 易支付 api.php.
	 *
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $creds
	 * @return array{ok: bool, paid: bool, trade_no?: string, amount_fen?: int, status?: string}
	 */
	private static function query_epay( array $order, array $creds ): array {
		$pid = trim( (string) ( $creds['xiaodou_pid'] ?? '' ) );
		$key = trim( (string) ( $creds['xiaodou_key'] ?? '' ) );
		if ( $pid === '' || $key === '' ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$gateway_url = rtrim( (string) $creds['xiaodou_gateway_url'], '/' );
		$url = add_query_arg(
			array(
				'act'          => 'order',
				'pid'          => $pid,
				'key'          => $key,
				'out_trade_no' => (string) $order['out_trade_no'],
			),
			$gateway_url . '/api.php'
		);

		$response = wp_remote_get( $url, array( 'timeout' => 12 ) );
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || (int) ( $decoded['code'] ?? 0 ) !== 1 ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$status     = (int) ( $decoded['status'] ?? 0 );
		$is_paid    = ( 1 === $status );
		$amount_fen = isset( $decoded['money'] ) ? (int) round( ( (float) $decoded['money'] ) * 100 ) : -1;

		if ( $is_paid && $amount_fen !== (int) $order['amount_fen'] ) {
			SL_DB::log_audit( 'xiaodou_amount_mismatch', '订单 ' . $order['out_trade_no'] . ' 应付分=' . $order['amount_fen'] . ' 实付分=' . $amount_fen );
			return array( 'ok' => false, 'paid' => false, 'status' => 'AMOUNT_MISMATCH' );
		}

		return array(
			'ok'         => true,
			'paid'       => $is_paid,
			'trade_no'   => sanitize_text_field( (string) ( $decoded['trade_no'] ?? '' ) ),
			'amount_fen' => $amount_fen,
			'status'     => $is_paid ? 'PAID' : 'PENDING',
		);
	}

	/**
	 * Verify 易支付 async notification parameters.
	 *
	 * @param array<string, mixed> $params
	 * @return array{ok: bool, out_trade_no?: string, trade_no?: string, amount_fen?: int, reason?: string}
	 */
	public static function verify_epay_notify( array $params ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		$pid   = trim( (string) ( $creds['xiaodou_pid'] ?? '' ) );
		$key   = trim( (string) ( $creds['xiaodou_key'] ?? '' ) );
		if ( $pid === '' || $key === '' ) {
			return array( 'ok' => false, 'reason' => 'missing_config' );
		}

		if ( empty( $params['sign'] ) || empty( $params['out_trade_no'] ) ) {
			return array( 'ok' => false, 'reason' => 'missing_params' );
		}

		if ( isset( $params['pid'] ) && ! hash_equals( $pid, trim( (string) $params['pid'] ) ) ) {
			return array( 'ok' => false, 'reason' => 'pid_mismatch' );
		}

		$expected_sign = self::epay_sign( $params, $key );
		if ( ! hash_equals( strtolower( $expected_sign ), strtolower( (string) $params['sign'] ) ) ) {
			return array( 'ok' => false, 'reason' => 'bad_signature' );
		}

		if ( (string) ( $params['trade_status'] ?? '' ) !== 'TRADE_SUCCESS' ) {
			return array( 'ok' => false, 'reason' => 'non_final_status' );
		}

		return array(
			'ok'           => true,
			'out_trade_no' => sanitize_text_field( (string) $params['out_trade_no'] ),
			'trade_no'     => sanitize_text_field( (string) ( $params['trade_no'] ?? '' ) ),
			'amount_fen'   => isset( $params['money'] ) ? (int) round( ( (float) $params['money'] ) * 100 ) : -1,
		);
	}

	/**
	 * Mode 2: 小豆支付开放平台原生 v1 API (POST /api/open/v1/payments).
	 * Uses RSA2 signing with XD-Signature-v1 headers.
	 *
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $creds
	 * @return array{ok: bool, qr_code?: string, pay_url?: string, message?: string}
	 */
	private static function create_openapi_v1( array $order, string $channel, array $creds ): array {
		$app_id   = trim( (string) ( $creds['xiaodou_app_id'] ?? '' ) );
		$kid      = trim( (string) ( $creds['xiaodou_kid'] ?? '' ) );
		$priv_key = (string) ( $creds['xiaodou_merchant_privkey'] ?? '' );

		if ( $app_id === '' || $kid === '' || trim( $priv_key ) === '' ) {
			return array( 'ok' => false, 'message' => '小豆支付开放平台 v1 模式缺少 App ID、Key ID 或商家 RSA2 私钥。' );
		}

		$public      = SL_Security_Vault::get_public_settings();
		$gateway_url = rtrim( (string) $creds['xiaodou_gateway_url'], '/' );
		$path        = '/api/open/v1/payments';
		$body_arr    = array(
			'requestId'  => 'req_' . wp_generate_uuid4(),
			'outTradeNo' => (string) $order['out_trade_no'],
			'amountFen'  => (int) $order['amount_fen'],
			'subject'    => sl_safe_substr( (string) ( $public['order_subject'] ?: '站点支持与打赏' ), 0, 64 ),
			'channel'    => ( 'alipay' === $channel ) ? 'ALIPAY' : 'WECHAT',
			'notifyUrl'  => rest_url( 'sponsor-ledger/v1/notify/xiaodou' ),
			'returnUrl'  => home_url( '/' ),
		);

		$body_json = (string) wp_json_encode( $body_arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$headers   = self::build_xd_signature_headers( 'POST', $path, '', $body_json, $app_id, $kid, $priv_key );
		if ( empty( $headers ) ) {
			return array( 'ok' => false, 'message' => '小豆开放平台 RSA2 私钥签名失败，请核对私钥格式。' );
		}
		$headers['Content-Type'] = 'application/json';

		$response = wp_remote_post(
			$gateway_url . $path,
			array(
				'timeout' => 15,
				'headers' => $headers,
				'body'    => $body_json,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => '连接小豆开放平台失败：' . $response->get_error_message() );
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $decoded ) ) {
			$err = is_array( $decoded ) ? ( $decoded['message'] ?? ( $decoded['msg'] ?? 'HTTP ' . $code ) ) : 'HTTP ' . $code;
			return array( 'ok' => false, 'message' => '小豆开放平台下单失败：' . sanitize_text_field( (string) $err ) );
		}

		$data    = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : $decoded;
		$qr_code = (string) ( $data['qrCode'] ?? '' );
		$pay_url = (string) ( $data['payUrl'] ?? '' );

		if ( $qr_code === '' && $pay_url === '' ) {
			return array( 'ok' => false, 'message' => '小豆开放平台未返回 qrCode 或 payUrl。' );
		}

		return array(
			'ok'      => true,
			'qr_code' => $qr_code !== '' ? $qr_code : $pay_url,
			'pay_url' => $pay_url,
		);
	}

	/**
	 * Query status via 小豆开放平台 v1 API.
	 *
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $creds
	 * @return array{ok: bool, paid: bool, trade_no?: string, amount_fen?: int, status?: string}
	 */
	private static function query_openapi_v1( array $order, array $creds ): array {
		$app_id   = trim( (string) ( $creds['xiaodou_app_id'] ?? '' ) );
		$kid      = trim( (string) ( $creds['xiaodou_kid'] ?? '' ) );
		$priv_key = (string) ( $creds['xiaodou_merchant_privkey'] ?? '' );

		if ( $app_id === '' || $kid === '' || trim( $priv_key ) === '' ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$gateway_url = rtrim( (string) $creds['xiaodou_gateway_url'], '/' );
		$path        = '/api/open/v1/payments/' . rawurlencode( (string) $order['out_trade_no'] );
		$headers     = self::build_xd_signature_headers( 'GET', $path, '', '', $app_id, $kid, $priv_key );
		if ( empty( $headers ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$response = wp_remote_get(
			$gateway_url . $path,
			array(
				'timeout' => 12,
				'headers' => $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$data       = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : $decoded;
		$status     = strtoupper( (string) ( $data['status'] ?? '' ) );
		$is_paid    = in_array( $status, array( 'PAID', 'SUCCEEDED', 'SUCCESS' ), true );
		$amount_fen = isset( $data['amountFen'] ) ? (int) $data['amountFen'] : -1;

		if ( $is_paid && $amount_fen >= 0 && $amount_fen !== (int) $order['amount_fen'] ) {
			SL_DB::log_audit( 'xiaodou_v1_amount_mismatch', '订单 ' . $order['out_trade_no'] . ' 应付分=' . $order['amount_fen'] . ' 实付分=' . $amount_fen );
			return array( 'ok' => false, 'paid' => false, 'status' => 'AMOUNT_MISMATCH' );
		}

		return array(
			'ok'         => true,
			'paid'       => $is_paid,
			'trade_no'   => sanitize_text_field( (string) ( $data['channelTradeNo'] ?? ( $data['tradeNo'] ?? '' ) ) ),
			'amount_fen' => $amount_fen,
			'status'     => $status,
		);
	}

	/**
	 * Verify 小豆开放平台 v1 webhook raw body signature (XD-Webhook-v1).
	 *
	 * @param string               $raw_body
	 * @param array<string, mixed> $headers lowercase keys
	 * @return array{ok: bool, out_trade_no?: string, trade_no?: string, amount_fen?: int, reason?: string}
	 */
	public static function verify_openapi_webhook( string $raw_body, array $headers ): array {
		$creds   = SL_Security_Vault::get_effective_credentials();
		$pub_key = (string) ( $creds['xiaodou_platform_pubkey'] ?? '' );
		if ( trim( $pub_key ) === '' ) {
			return array( 'ok' => false, 'reason' => 'missing_platform_pubkey' );
		}

		$sig       = (string) ( $headers['x-xd-signature'] ?? '' );
		$timestamp = (string) ( $headers['x-xd-timestamp'] ?? '' );
		$event_id  = (string) ( $headers['x-xd-event-id'] ?? '' );
		if ( $sig === '' || $timestamp === '' ) {
			return array( 'ok' => false, 'reason' => 'missing_headers' );
		}

		$body_hash = hash( 'sha256', $raw_body );
		$canonical = implode( "\n", array( 'XD-Webhook-v1', $timestamp, $event_id, $body_hash ) );

		$pem = SL_Security_Vault::format_pem_key( $pub_key, 'PUBLIC' );
		$res = openssl_pkey_get_public( $pem );
		if ( ! $res ) {
			return array( 'ok' => false, 'reason' => 'invalid_pubkey' );
		}
		$sig_bin = base64_decode( $sig, true );
		if ( false === $sig_bin ) {
			return array( 'ok' => false, 'reason' => 'invalid_sig_b64' );
		}

		$verified = ( 1 === openssl_verify( $canonical, $sig_bin, $res, OPENSSL_ALGO_SHA256 ) );
		if ( ! $verified ) {
			return array( 'ok' => false, 'reason' => 'bad_signature' );
		}

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) ) {
			return array( 'ok' => false, 'reason' => 'invalid_json' );
		}

		$data   = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : $payload;
		$status = strtoupper( (string) ( $data['status'] ?? '' ) );
		if ( ! in_array( $status, array( 'PAID', 'SUCCEEDED', 'SUCCESS' ), true ) ) {
			return array( 'ok' => false, 'reason' => 'non_final_status' );
		}

		return array(
			'ok'           => true,
			'out_trade_no' => sanitize_text_field( (string) ( $data['outTradeNo'] ?? '' ) ),
			'trade_no'     => sanitize_text_field( (string) ( $data['channelTradeNo'] ?? ( $data['tradeNo'] ?? '' ) ) ),
			'amount_fen'   => isset( $data['amountFen'] ) ? (int) $data['amountFen'] : -1,
		);
	}

	/**
	 * Build XD-Signature-v1 request headers.
	 *
	 * @return array<string, string>
	 */
	private static function build_xd_signature_headers( string $method, string $path, string $query, string $body, string $app_id, string $kid, string $private_key ): array {
		$timestamp = (string) round( microtime( true ) * 1000 );
		$nonce     = bin2hex( random_bytes( 16 ) );
		$body_hash = hash( 'sha256', $body );

		$canonical = implode(
			"\n",
			array(
				'XD-Signature-v1',
				strtoupper( $method ),
				$path,
				$query,
				$body_hash,
				$timestamp,
				$nonce,
			)
		);

		$pem = SL_Security_Vault::format_pem_key( $private_key, 'PRIVATE' );
		$res = openssl_pkey_get_private( $pem );
		if ( ! $res ) {
			return array();
		}
		$signature = '';
		if ( ! openssl_sign( $canonical, $signature, $res, OPENSSL_ALGO_SHA256 ) ) {
			return array();
		}

		return array(
			'X-XD-App-Id'    => $app_id,
			'X-XD-Key-Id'    => $kid,
			'X-XD-Timestamp' => $timestamp,
			'X-XD-Nonce'     => $nonce,
			'X-XD-Signature' => base64_encode( $signature ),
		);
	}

	/**
	 * Standard 易支付 MD5 signing.
	 *
	 * @param array<string, mixed> $params
	 */
	private static function epay_sign( array $params, string $key ): string {
		$filtered = array();
		foreach ( $params as $k => $v ) {
			if ( in_array( $k, array( 'sign', 'sign_type' ), true ) || '' === $v || null === $v ) {
				continue;
			}
			$filtered[ $k ] = (string) $v;
		}
		ksort( $filtered );
		$pairs = array();
		foreach ( $filtered as $k => $v ) {
			$pairs[] = $k . '=' . $v;
		}
		return md5( implode( '&', $pairs ) . $key );
	}
}
