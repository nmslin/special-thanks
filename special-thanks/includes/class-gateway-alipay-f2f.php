<?php
/**
 * Alipay Face-to-Face (当面付) Gateway.
 * Uses alipay.trade.precreate, alipay.trade.query, and RSA2 async notification verification.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SL_Gateway_Alipay_F2F {

	const GATEWAY_PROD    = 'https://openapi.alipay.com/gateway.do';
	const GATEWAY_SANDBOX = 'https://openapi-sandbox.dl.alipaydev.com/gateway.do';

	/**
	 * Build gateway endpoint based on sandbox flag.
	 *
	 * @param array<string, mixed> $creds
	 */
	private static function endpoint( array $creds ): string {
		return ! empty( $creds['alipay_sandbox'] ) ? self::GATEWAY_SANDBOX : self::GATEWAY_PROD;
	}

	/**
	 * Precreate QR code order (alipay.trade.precreate).
	 *
	 * @param array<string, mixed> $order
	 * @return array{ok: bool, qr_code?: string, pay_url?: string, message?: string}
	 */
	public static function precreate( array $order ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		if ( empty( $creds['alipay_enabled'] ) || empty( $creds['alipay_app_id'] ) || empty( $creds['alipay_private_key'] ) || empty( $creds['alipay_public_key'] ) ) {
			return array( 'ok' => false, 'message' => '支付宝当面付通道尚未完整配置。' );
		}

		$public = SL_Security_Vault::get_public_settings();
		$amount_yuan = number_format( ( (int) $order['amount_fen'] ) / 100, 2, '.', '' );
		$notify_url  = rest_url( 'sponsor-ledger/v1/notify/alipay' );

		$biz_content = array(
			'out_trade_no'    => (string) $order['out_trade_no'],
			'total_amount'    => $amount_yuan,
			'subject'         => sl_safe_substr( (string) ( $public['order_subject'] ?: '站点支持与打赏' ), 0, 64 ),
			'timeout_express' => '15m',
		);

		$params = array(
			'app_id'      => trim( (string) $creds['alipay_app_id'] ),
			'method'      => 'alipay.trade.precreate',
			'format'      => 'JSON',
			'charset'     => 'utf-8',
			'sign_type'   => 'RSA2',
			'timestamp'   => current_time( 'Y-m-d H:i:s' ),
			'version'     => '1.0',
			'notify_url'  => $notify_url,
			'biz_content' => wp_json_encode( $biz_content, JSON_UNESCAPED_UNICODE ),
		);

		$sign = self::sign_rsa2( $params, (string) $creds['alipay_private_key'] );
		if ( $sign === '' ) {
			return array( 'ok' => false, 'message' => '支付宝应用私钥签名失败，请检查私钥格式。' );
		}
		$params['sign'] = $sign;

		$response = wp_remote_post(
			self::endpoint( $creds ),
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8' ),
				'body'    => $params,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => '连接支付宝网关失败：' . $response->get_error_message() );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = (string) wp_remote_retrieve_body( $response );
		$decoded   = json_decode( $raw_body, true );

		// Alipay may respond in GBK/GB18030 on some gateway errors; retry decoding as UTF-8.
		if ( ! is_array( $decoded ) && $raw_body !== '' && function_exists( 'mb_convert_encoding' ) ) {
			$utf8_body = @mb_convert_encoding( $raw_body, 'UTF-8', 'GB18030,GBK,GB2312,UTF-8' );
			if ( is_string( $utf8_body ) ) {
				$decoded = json_decode( $utf8_body, true );
				if ( is_array( $decoded ) ) {
					$raw_body = $utf8_body;
				}
			}
		}

		if ( is_array( $decoded ) && isset( $decoded['error_response'] ) && is_array( $decoded['error_response'] ) ) {
			$err = $decoded['error_response'];
			$code = (string) ( $err['code'] ?? '' );
			$sub_code = (string) ( $err['sub_code'] ?? '' );
			$msg = (string) ( $err['sub_msg'] ?? ( $err['msg'] ?? '网关错误' ) );
			return array(
				'ok'      => false,
				'message' => '支付宝当面付报错（' . trim( $code . ' ' . $sub_code ) . '）：' . sanitize_text_field( $msg ),
			);
		}

		if ( ! is_array( $decoded ) || ! isset( $decoded['alipay_trade_precreate_response'] ) ) {
			$snippet = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $raw_body ) ) );
			if ( function_exists( 'mb_substr' ) ) {
				$snippet = mb_substr( $snippet, 0, 160, 'UTF-8' );
			} else {
				$snippet = substr( $snippet, 0, 160 );
			}
			$detail = $snippet !== '' ? $snippet : '响应体为空';
			return array(
				'ok'      => false,
				'message' => '支付宝返回数据无法解析（HTTP ' . $http_code . '）：' . $detail,
			);
		}

		$res = $decoded['alipay_trade_precreate_response'];
		if ( ( $res['code'] ?? '' ) !== '10000' || empty( $res['qr_code'] ) ) {
			$err = $res['sub_msg'] ?? ( $res['msg'] ?? '预下单失败' );
			return array( 'ok' => false, 'message' => '支付宝当面付下单失败：' . sanitize_text_field( (string) $err ) );
		}

		// Verify synchronous response signature when present.
		if ( ! empty( $decoded['sign'] ) ) {
			$res_json = wp_json_encode( $res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( is_string( $res_json ) ) {
				// Only enforce if raw substring is extractable cleanly.
				$extracted = self::extract_raw_json_node( $raw_body, 'alipay_trade_precreate_response' );
				if ( $extracted !== '' && ! self::verify_raw_rsa2( $extracted, (string) $decoded['sign'], (string) $creds['alipay_public_key'] ) ) {
					SL_DB::log_audit( 'alipay_sync_sign_failed', '订单 ' . $order['out_trade_no'] . ' 同步响应验签失败' );
					return array( 'ok' => false, 'message' => '支付宝响应验签未通过，已中断支付展示。' );
				}
			}
		}

		return array(
			'ok'      => true,
			'qr_code' => (string) $res['qr_code'],
			'pay_url' => '',
		);
	}

	/**
	 * Query order status directly from Alipay (alipay.trade.query).
	 *
	 * @param array<string, mixed> $order
	 * @return array{ok: bool, paid: bool, trade_no?: string, amount_fen?: int, status?: string}
	 */
	public static function query( array $order ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		if ( empty( $creds['alipay_app_id'] ) || empty( $creds['alipay_private_key'] ) || empty( $creds['alipay_public_key'] ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$params = array(
			'app_id'      => trim( (string) $creds['alipay_app_id'] ),
			'method'      => 'alipay.trade.query',
			'format'      => 'JSON',
			'charset'     => 'utf-8',
			'sign_type'   => 'RSA2',
			'timestamp'   => current_time( 'Y-m-d H:i:s' ),
			'version'     => '1.0',
			'biz_content' => wp_json_encode( array( 'out_trade_no' => (string) $order['out_trade_no'] ) ),
		);

		$sign = self::sign_rsa2( $params, (string) $creds['alipay_private_key'] );
		if ( $sign === '' ) {
			return array( 'ok' => false, 'paid' => false );
		}
		$params['sign'] = $sign;

		$response = wp_remote_post(
			self::endpoint( $creds ),
			array(
				'timeout' => 12,
				'body'    => $params,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'paid' => false );
		}

		$raw_body = wp_remote_retrieve_body( $response );
		$decoded  = json_decode( $raw_body, true );
		$res      = $decoded['alipay_trade_query_response'] ?? null;
		if ( ! is_array( $res ) || ( $res['code'] ?? '' ) !== '10000' ) {
			return array( 'ok' => false, 'paid' => false );
		}

		// Verify response signature if present.
		if ( ! empty( $decoded['sign'] ) ) {
			$extracted = self::extract_raw_json_node( $raw_body, 'alipay_trade_query_response' );
			if ( $extracted !== '' && ! self::verify_raw_rsa2( $extracted, (string) $decoded['sign'], (string) $creds['alipay_public_key'] ) ) {
				SL_DB::log_audit( 'alipay_query_sign_failed', '查单 ' . $order['out_trade_no'] . ' 验签失败' );
				return array( 'ok' => false, 'paid' => false );
			}
		}

		$trade_status = (string) ( $res['trade_status'] ?? '' );
		$is_paid      = in_array( $trade_status, array( 'TRADE_SUCCESS', 'TRADE_FINISHED' ), true );
		$amount_fen   = isset( $res['total_amount'] ) ? (int) round( ( (float) $res['total_amount'] ) * 100 ) : -1;

		if ( $is_paid && $amount_fen !== (int) $order['amount_fen'] ) {
			SL_DB::log_audit( 'alipay_amount_mismatch', '订单 ' . $order['out_trade_no'] . ' 应付分=' . $order['amount_fen'] . ' 实付分=' . $amount_fen );
			return array( 'ok' => false, 'paid' => false, 'status' => 'AMOUNT_MISMATCH' );
		}

		return array(
			'ok'         => true,
			'paid'       => $is_paid,
			'trade_no'   => (string) ( $res['trade_no'] ?? '' ),
			'amount_fen' => $amount_fen,
			'status'     => $trade_status,
		);
	}

	/**
	 * Verify Alipay async notification POST parameters.
	 *
	 * @param array<string, mixed> $post_params
	 * @return array{ok: bool, out_trade_no?: string, trade_no?: string, amount_fen?: int, reason?: string}
	 */
	public static function verify_notify( array $post_params ): array {
		$creds = SL_Security_Vault::get_effective_credentials();
		if ( empty( $creds['alipay_public_key'] ) || empty( $creds['alipay_app_id'] ) ) {
			return array( 'ok' => false, 'reason' => 'missing_config' );
		}

		if ( empty( $post_params['sign'] ) || empty( $post_params['out_trade_no'] ) ) {
			return array( 'ok' => false, 'reason' => 'missing_params' );
		}

		$sign      = (string) $post_params['sign'];
		$sign_type = strtoupper( (string) ( $post_params['sign_type'] ?? 'RSA2' ) );
		if ( 'RSA2' !== $sign_type ) {
			return array( 'ok' => false, 'reason' => 'invalid_sign_type' );
		}

		$to_verify = array();
		foreach ( $post_params as $k => $v ) {
			if ( in_array( $k, array( 'sign', 'sign_type' ), true ) || '' === $v || null === $v ) {
				continue;
			}
			$to_verify[ $k ] = (string) $v;
		}
		ksort( $to_verify );
		$sign_str = self::build_kv_string( $to_verify );

		if ( ! self::verify_raw_rsa2( $sign_str, $sign, (string) $creds['alipay_public_key'] ) ) {
			return array( 'ok' => false, 'reason' => 'bad_signature' );
		}

		// Verify app_id matches configured merchant app_id.
		if ( isset( $post_params['app_id'] ) && ! hash_equals( trim( (string) $creds['alipay_app_id'] ), trim( (string) $post_params['app_id'] ) ) ) {
			return array( 'ok' => false, 'reason' => 'app_id_mismatch' );
		}

		$trade_status = (string) ( $post_params['trade_status'] ?? '' );
		if ( ! in_array( $trade_status, array( 'TRADE_SUCCESS', 'TRADE_FINISHED' ), true ) ) {
			return array( 'ok' => false, 'reason' => 'non_final_status' );
		}

		return array(
			'ok'           => true,
			'out_trade_no' => sanitize_text_field( (string) $post_params['out_trade_no'] ),
			'trade_no'     => sanitize_text_field( (string) ( $post_params['trade_no'] ?? '' ) ),
			'amount_fen'   => isset( $post_params['total_amount'] ) ? (int) round( ( (float) $post_params['total_amount'] ) * 100 ) : -1,
		);
	}

	/**
	 * Build k=v&k2=v2 string without URL encoding.
	 *
	 * @param array<string, string> $params
	 */
	private static function build_kv_string( array $params ): string {
		$pairs = array();
		foreach ( $params as $k => $v ) {
			$pairs[] = $k . '=' . $v;
		}
		return implode( '&', $pairs );
	}

	/**
	 * Sign params array with RSA2 (SHA256withRSA).
	 *
	 * @param array<string, string> $params
	 */
	private static function sign_rsa2( array $params, string $private_key ): string {
		$filtered = array();
		foreach ( $params as $k => $v ) {
			if ( 'sign' === $k || '' === $v || null === $v ) {
				continue;
			}
			$filtered[ $k ] = (string) $v;
		}
		ksort( $filtered );
		$data = self::build_kv_string( $filtered );

		$pem = SL_Security_Vault::format_pem_key( $private_key, 'PRIVATE' );
		$res = openssl_pkey_get_private( $pem );
		if ( ! $res ) {
			return '';
		}
		$signature = '';
		$ok = openssl_sign( $data, $signature, $res, OPENSSL_ALGO_SHA256 );
		return $ok ? base64_encode( $signature ) : '';
	}

	private static function verify_raw_rsa2( string $content, string $sign_base64, string $public_key ): bool {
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
	 * Extract raw JSON object string for a top-level key so Alipay RSA2 verification matches byte-for-byte.
	 */
	private static function extract_raw_json_node( string $raw_body, string $node_name ): string {
		$marker = '"' . $node_name . '"';
		$pos = strpos( $raw_body, $marker );
		if ( false === $pos ) {
			return '';
		}
		$start = strpos( $raw_body, '{', $pos + strlen( $marker ) );
		if ( false === $start ) {
			return '';
		}

		$len = strlen( $raw_body );
		$depth = 0;
		$in_string = false;
		$escape = false;

		for ( $i = $start; $i < $len; $i++ ) {
			$ch = $raw_body[ $i ];
			if ( $in_string ) {
				if ( $escape ) {
					$escape = false;
				} elseif ( '\\' === $ch ) {
					$escape = true;
				} elseif ( '"' === $ch ) {
					$in_string = false;
				}
				continue;
			}
			if ( '"' === $ch ) {
				$in_string = true;
			} elseif ( '{' === $ch ) {
				$depth++;
			} elseif ( '}' === $ch ) {
				$depth--;
				if ( 0 === $depth ) {
					return substr( $raw_body, $start, $i - $start + 1 );
				}
			}
		}
		return '';
	}
}
