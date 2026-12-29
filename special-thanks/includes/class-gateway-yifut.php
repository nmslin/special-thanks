<?php
/**
 * YiFuT (易付通 - https://www.yifut.com/) Payment Gateway.
 *
 * Supports both official modes documented at https://www.yifut.com/doc:
 * 1. 'v2' (recommended) — SHA256WithRSA signing via /api/pay/create and /api/pay/query
 * 2. 'v1' (legacy)      — MD5 signing via /mapi.php and /api.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SL_Gateway_Yifut {

	const DEFAULT_GATEWAY = 'https://www.yifut.com';

	/**
	 * Create payment order on 易付通.
	 *
	 * @param array<string, mixed> $order
	 * @param string               $channel 'alipay' or 'wxpay'
	 * @return array{ok: bool, qr_code?: string, pay_url?: string, message?: string}
	 */
	public static function create_order( array $order, string $channel = 'alipay' ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		if ( empty( $creds['yifut_enabled'] ) ) {
			return array( 'ok' => false, 'message' => '易付通通道尚未启用。' );
		}

		$mode = (string) ( $creds['yifut_mode'] ?? 'v2' );
		if ( 'v1' === $mode ) {
			return self::create_v1( $order, $channel, $creds );
		}
		return self::create_v2( $order, $channel, $creds );
	}

	/**
	 * Query order status on 易付通.
	 *
	 * @param array<string, mixed> $order
	 * @return array{ok: bool, paid: bool, trade_no?: string, amount_fen?: int, status?: string}
	 */
	public static function query( array $order ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		$mode  = (string) ( $creds['yifut_mode'] ?? 'v2' );
		if ( 'v1' === $mode ) {
			return self::query_v1( $order, $creds );
		}
		return self::query_v2( $order, $creds );
	}

	/**
	 * Verify 易付通 async callback parameters (auto-selects V2 RSA or V1 MD5 based on configured mode).
	 *
	 * @param array<string, mixed> $params
	 * @return array{ok: bool, out_trade_no?: string, trade_no?: string, amount_fen?: int, reason?: string}
	 */
	public static function verify_notify( array $params ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		$pid   = trim( (string) ( $creds['yifut_pid'] ?? '' ) );
		$mode  = (string) ( $creds['yifut_mode'] ?? 'v2' );

		if ( $pid === '' || empty( $params['sign'] ) || empty( $params['out_trade_no'] ) ) {
			return array( 'ok' => false, 'reason' => 'missing_params' );
		}

		if ( isset( $params['pid'] ) && ! hash_equals( $pid, trim( (string) $params['pid'] ) ) ) {
			return array( 'ok' => false, 'reason' => 'pid_mismatch' );
		}

		if ( 'v1' === $mode ) {
			$key = trim( (string) ( $creds['yifut_key'] ?? '' ) );
			if ( $key === '' ) {
				return array( 'ok' => false, 'reason' => 'missing_key' );
			}
			$expected = self::md5_sign( $params, $key );
			if ( ! hash_equals( strtolower( $expected ), strtolower( (string) $params['sign'] ) ) ) {
				return array( 'ok' => false, 'reason' => 'bad_signature' );
			}
		} else {
			$pub_key = (string) ( $creds['yifut_platform_pubkey'] ?? '' );
			if ( trim( $pub_key ) === '' ) {
				return array( 'ok' => false, 'reason' => 'missing_platform_pubkey' );
			}
			$sign_str = self::build_sign_string( $params );
			if ( ! self::verify_rsa( $sign_str, (string) $params['sign'], $pub_key ) ) {
				return array( 'ok' => false, 'reason' => 'bad_signature' );
			}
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
	 * Resolve configured gateway base URL.
	 *
	 * @param array<string, mixed> $creds
	 */
	private static function gateway_url( array $creds ): string {
		$url = trim( (string) ( $creds['yifut_gateway_url'] ?? '' ) );
		return $url !== '' ? rtrim( $url, '/' ) : self::DEFAULT_GATEWAY;
	}

	/**
	 * V2 Create Order: POST /api/pay/create (SHA256WithRSA).
	 *
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $creds
	 * @return array{ok: bool, qr_code?: string, pay_url?: string, message?: string}
	 */
	private static function create_v2( array $order, string $channel, array $creds ): array {
		$pid      = trim( (string) ( $creds['yifut_pid'] ?? '' ) );
		$priv_key = (string) ( $creds['yifut_merchant_privkey'] ?? '' );
		if ( $pid === '' || trim( $priv_key ) === '' ) {
			return array( 'ok' => false, 'message' => '易付通 V2 模式缺少商户 ID 或商户私钥。' );
		}

		$public = SL_Security_Vault::get_public_settings();
		$params = array(
			'pid'          => $pid,
			'method'       => 'web',
			'device'       => wp_is_mobile() ? 'mobile' : 'pc',
			'type'         => ( 'wxpay' === $channel ) ? 'wxpay' : 'alipay',
			'out_trade_no' => (string) $order['out_trade_no'],
			'notify_url'   => rest_url( 'sponsor-ledger/v1/notify/yifut' ),
			'return_url'   => home_url( '/' ),
			'name'         => sl_safe_substr( (string) ( $public['order_subject'] ?: '站点支持与打赏' ), 0, 64 ),
			'money'        => number_format( ( (int) $order['amount_fen'] ) / 100, 2, '.', '' ),
			'clientip'     => SL_Security_Vault::get_client_ip(),
			'timestamp'    => (string) time(),
		);

		$sign = self::sign_rsa( self::build_sign_string( $params ), $priv_key );
		if ( $sign === '' ) {
			return array( 'ok' => false, 'message' => '易付通商户 RSA 私钥签名失败，请检查私钥格式。' );
		}
		$params['sign']      = $sign;
		$params['sign_type'] = 'RSA';

		$response = wp_remote_post(
			self::gateway_url( $creds ) . '/api/pay/create',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8' ),
				'body'    => $params,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => '连接易付通网关失败：' . $response->get_error_message() );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = (string) wp_remote_retrieve_body( $response );
		$decoded   = json_decode( $raw_body, true );
		if ( ! is_array( $decoded ) || (int) ( $decoded['code'] ?? -1 ) !== 0 ) {
			if ( is_array( $decoded ) ) {
				$msg = (string) ( $decoded['msg'] ?? '下单失败' );
			} else {
				$snippet = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $raw_body ) ) );
				$snippet = function_exists( 'mb_substr' ) ? mb_substr( $snippet, 0, 160, 'UTF-8' ) : substr( $snippet, 0, 160 );
				$msg = '响应格式异常（HTTP ' . $http_code . '）：' . ( $snippet !== '' ? $snippet : '响应体为空' );
			}
			return array( 'ok' => false, 'message' => '易付通下单失败：' . sanitize_text_field( $msg ) );
		}

		// Verify synchronous response RSA signature when platform public key is configured.
		$pub_key = (string) ( $creds['yifut_platform_pubkey'] ?? '' );
		if ( trim( $pub_key ) !== '' && ! empty( $decoded['sign'] ) ) {
			if ( ! self::verify_rsa( self::build_sign_string( $decoded ), (string) $decoded['sign'], $pub_key ) ) {
				SL_DB::log_audit( 'yifut_sync_sign_failed', '订单 ' . $order['out_trade_no'] . ' 易付通同步响应验签失败' );
				return array( 'ok' => false, 'message' => '易付通响应验签失败，已中断支付展示。' );
			}
		}

		$pay_type = (string) ( $decoded['pay_type'] ?? '' );
		$pay_info = (string) ( $decoded['pay_info'] ?? '' );
		if ( $pay_info === '' ) {
			return array( 'ok' => false, 'message' => '易付通未返回支付链接或二维码内容。' );
		}

		$qr_code = $pay_info;
		$pay_url = ( in_array( $pay_type, array( 'jump', 'html', 'urlscheme' ), true ) ) ? $pay_info : '';

		return array(
			'ok'      => true,
			'qr_code' => $qr_code,
			'pay_url' => $pay_url,
		);
	}

	/**
	 * V2 Query Order: POST /api/pay/query (SHA256WithRSA).
	 *
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $creds
	 * @return array{ok: bool, paid: bool, trade_no?: string, amount_fen?: int, status?: string}
	 */
	private static function query_v2( array $order, array $creds ): array {
		$pid      = trim( (string) ( $creds['yifut_pid'] ?? '' ) );
		$priv_key = (string) ( $creds['yifut_merchant_privkey'] ?? '' );
		if ( $pid === '' || trim( $priv_key ) === '' ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$params = array(
			'pid'          => $pid,
			'out_trade_no' => (string) $order['out_trade_no'],
			'timestamp'    => (string) time(),
		);
		$sign = self::sign_rsa( self::build_sign_string( $params ), $priv_key );
		if ( $sign === '' ) {
			return array( 'ok' => false, 'paid' => false );
		}
		$params['sign']      = $sign;
		$params['sign_type'] = 'RSA';

		$response = wp_remote_post(
			self::gateway_url( $creds ) . '/api/pay/query',
			array(
				'timeout' => 12,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8' ),
				'body'    => $params,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || (int) ( $decoded['code'] ?? -1 ) !== 0 ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$is_paid    = ( (int) ( $decoded['status'] ?? 0 ) === 1 );
		$amount_fen = isset( $decoded['money'] ) ? (int) round( ( (float) $decoded['money'] ) * 100 ) : -1;

		if ( $is_paid && $amount_fen >= 0 && $amount_fen !== (int) $order['amount_fen'] ) {
			SL_DB::log_audit( 'yifut_amount_mismatch', '订单 ' . $order['out_trade_no'] . ' 应付分=' . $order['amount_fen'] . ' 实付分=' . $amount_fen );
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
	 * V1 Legacy Create Order: POST /mapi.php (MD5).
	 *
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $creds
	 * @return array{ok: bool, qr_code?: string, pay_url?: string, message?: string}
	 */
	private static function create_v1( array $order, string $channel, array $creds ): array {
		$pid = trim( (string) ( $creds['yifut_pid'] ?? '' ) );
		$key = trim( (string) ( $creds['yifut_key'] ?? '' ) );
		if ( $pid === '' || $key === '' ) {
			return array( 'ok' => false, 'message' => '易付通 V1 模式缺少商户 ID 或商户密钥。' );
		}

		$public = SL_Security_Vault::get_public_settings();
		$params = array(
			'pid'          => $pid,
			'type'         => ( 'wxpay' === $channel ) ? 'wxpay' : 'alipay',
			'out_trade_no' => (string) $order['out_trade_no'],
			'notify_url'   => rest_url( 'sponsor-ledger/v1/notify/yifut' ),
			'return_url'   => home_url( '/' ),
			'name'         => sl_safe_substr( (string) ( $public['order_subject'] ?: '站点支持与打赏' ), 0, 64 ),
			'money'        => number_format( ( (int) $order['amount_fen'] ) / 100, 2, '.', '' ),
			'clientip'     => SL_Security_Vault::get_client_ip(),
			'device'       => wp_is_mobile() ? 'mobile' : 'pc',
		);
		$params['sign']      = self::md5_sign( $params, $key );
		$params['sign_type'] = 'MD5';

		$response = wp_remote_post(
			self::gateway_url( $creds ) . '/mapi.php',
			array(
				'timeout' => 15,
				'body'    => $params,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => '连接易付通网关失败：' . $response->get_error_message() );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = (string) wp_remote_retrieve_body( $response );
		$decoded   = json_decode( $raw_body, true );
		if ( ! is_array( $decoded ) || (int) ( $decoded['code'] ?? 0 ) !== 1 ) {
			if ( is_array( $decoded ) ) {
				$msg = (string) ( $decoded['msg'] ?? '下单失败' );
			} else {
				$snippet = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $raw_body ) ) );
				$snippet = function_exists( 'mb_substr' ) ? mb_substr( $snippet, 0, 160, 'UTF-8' ) : substr( $snippet, 0, 160 );
				$msg = '响应格式异常（HTTP ' . $http_code . '）：' . ( $snippet !== '' ? $snippet : '响应体为空' );
			}
			return array( 'ok' => false, 'message' => '易付通 V1 下单失败：' . sanitize_text_field( $msg ) );
		}

		$qr_code = (string) ( $decoded['qrcode'] ?? '' );
		$pay_url = (string) ( $decoded['payurl'] ?? ( $decoded['urlscheme'] ?? '' ) );
		if ( $qr_code === '' && $pay_url === '' ) {
			return array( 'ok' => false, 'message' => '易付通 V1 未返回二维码或收银台链接。' );
		}

		return array(
			'ok'      => true,
			'qr_code' => $qr_code !== '' ? $qr_code : $pay_url,
			'pay_url' => $pay_url,
		);
	}

	/**
	 * V1 Legacy Query Order: GET /api.php.
	 *
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $creds
	 * @return array{ok: bool, paid: bool, trade_no?: string, amount_fen?: int, status?: string}
	 */
	private static function query_v1( array $order, array $creds ): array {
		$pid = trim( (string) ( $creds['yifut_pid'] ?? '' ) );
		$key = trim( (string) ( $creds['yifut_key'] ?? '' ) );
		if ( $pid === '' || $key === '' ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$url = add_query_arg(
			array(
				'act'          => 'order',
				'pid'          => $pid,
				'key'          => $key,
				'out_trade_no' => (string) $order['out_trade_no'],
			),
			self::gateway_url( $creds ) . '/api.php'
		);

		$response = wp_remote_get( $url, array( 'timeout' => 12 ) );
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || (int) ( $decoded['code'] ?? 0 ) !== 1 ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$is_paid    = ( (int) ( $decoded['status'] ?? 0 ) === 1 );
		$amount_fen = isset( $decoded['money'] ) ? (int) round( ( (float) $decoded['money'] ) * 100 ) : -1;
		if ( $is_paid && $amount_fen >= 0 && $amount_fen !== (int) $order['amount_fen'] ) {
			SL_DB::log_audit( 'yifut_v1_amount_mismatch', '订单 ' . $order['out_trade_no'] . ' 应付分=' . $order['amount_fen'] . ' 实付分=' . $amount_fen );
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
	 * Build ASCII-sorted k=v&k2=v2 string excluding sign, sign_type, empty values, and arrays.
	 *
	 * @param array<string, mixed> $params
	 */
	private static function build_sign_string( array $params ): string {
		$filtered = array();
		foreach ( $params as $k => $v ) {
			if ( in_array( $k, array( 'sign', 'sign_type' ), true ) || is_array( $v ) || '' === $v || null === $v ) {
				continue;
			}
			$filtered[ $k ] = (string) $v;
		}
		ksort( $filtered );
		$pairs = array();
		foreach ( $filtered as $k => $v ) {
			$pairs[] = $k . '=' . $v;
		}
		return implode( '&', $pairs );
	}

	private static function sign_rsa( string $content, string $private_key ): string {
		$pem = SL_Security_Vault::format_pem_key( $private_key, 'PRIVATE' );
		$res = openssl_pkey_get_private( $pem );
		if ( ! $res ) {
			return '';
		}
		$sig = '';
		return openssl_sign( $content, $sig, $res, OPENSSL_ALGO_SHA256 ) ? base64_encode( $sig ) : '';
	}

	private static function verify_rsa( string $content, string $sign_base64, string $public_key ): bool {
		$pem = SL_Security_Vault::format_pem_key( $public_key, 'PUBLIC' );
		$res = openssl_pkey_get_public( $pem );
		if ( ! $res ) {
			return false;
		}
		$sig = base64_decode( $sign_base64, true );
		if ( false === $sig ) {
			return false;
		}
		return 1 === openssl_verify( $content, $sig, $res, OPENSSL_ALGO_SHA256 );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private static function md5_sign( array $params, string $key ): string {
		return md5( self::build_sign_string( $params ) . $key );
	}
}
