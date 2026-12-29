<?php
/**
 * Security Vault for Sponsor Ledger.
 *
 * Defends against unauthorized modification or database tampering of payment
 * API credentials (e.g. redirecting donations to an attacker's account):
 *
 * 1. wp-config.php constants ALWAYS take precedence and render admin fields read-only.
 * 2. Database-stored secrets are encrypted with AES-256-GCM using keys derived
 *    from WordPress salts (AUTH_KEY / SECURE_AUTH_KEY / NONCE_SALT).
 * 3. Every saved config stores an HMAC-SHA256 integrity seal ("fingerprint").
 *    Before creating any order or accepting any callback, the seal is verified.
 *    If tampered directly in DB, payments are halted immediately.
 * 4. Optional Config Lock + Admin password re-verification on credential changes.
 * 5. Never echoes plaintext keys in HTML, JSON, REST responses, or logs.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SL_Security_Vault {

	const OPTION_PUBLIC = 'sl_public_settings';
	const OPTION_VAULT  = 'sl_vault_encrypted';
	const OPTION_META   = 'sl_vault_meta';

	/**
	 * Map of credential keys => wp-config.php constant names.
	 *
	 * @return array<string, string>
	 */
	public static function constant_map(): array {
		return array(
			'alipay_enabled'      => 'SL_ALIPAY_ENABLED',
			'alipay_app_id'       => 'SL_ALIPAY_APP_ID',
			'alipay_private_key'  => 'SL_ALIPAY_PRIVATE_KEY',
			'alipay_public_key'   => 'SL_ALIPAY_PUBLIC_KEY',
			'alipay_sandbox'      => 'SL_ALIPAY_SANDBOX',

			'xiaodou_enabled'          => 'SL_XIAODOU_ENABLED',
			'xiaodou_mode'             => 'SL_XIAODOU_MODE', // 'epay' or 'openapi_v1'
			'xiaodou_gateway_url'      => 'SL_XIAODOU_GATEWAY_URL',
			'xiaodou_pid'              => 'SL_XIAODOU_PID',
			'xiaodou_key'              => 'SL_XIAODOU_KEY',
			'xiaodou_app_id'           => 'SL_XIAODOU_APP_ID',
			'xiaodou_kid'              => 'SL_XIAODOU_KID',
			'xiaodou_merchant_privkey' => 'SL_XIAODOU_MERCHANT_PRIVATE_KEY',
			'xiaodou_platform_pubkey'  => 'SL_XIAODOU_PLATFORM_PUBLIC_KEY',
			'xiaodou_channel_type'     => 'SL_XIAODOU_CHANNEL_TYPE', // 'all', 'alipay', 'wxpay'

			'yifut_enabled'            => 'SL_YIFUT_ENABLED',
			'yifut_mode'               => 'SL_YIFUT_MODE', // 'v2' (RSA) or 'v1' (MD5)
			'yifut_gateway_url'        => 'SL_YIFUT_GATEWAY_URL',
			'yifut_pid'                => 'SL_YIFUT_PID',
			'yifut_key'                => 'SL_YIFUT_KEY',
			'yifut_merchant_privkey'   => 'SL_YIFUT_MERCHANT_PRIVATE_KEY',
			'yifut_platform_pubkey'    => 'SL_YIFUT_PLATFORM_PUBLIC_KEY',
			'yifut_channel_type'       => 'SL_YIFUT_CHANNEL_TYPE', // 'all', 'alipay', 'wxpay'
		);
	}

	/**
	 * Check whether a specific field is locked by wp-config.php constant.
	 */
	public static function is_constant_locked( string $field ): bool {
		$map = self::constant_map();
		return isset( $map[ $field ] ) && defined( $map[ $field ] );
	}

	/**
	 * Derive distinct encryption and HMAC keys from WordPress salts.
	 *
	 * @return array{enc_key: string, mac_key: string}
	 */
	private static function derive_keys(): array {
		$auth   = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$secure = defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '';
		$salt   = defined( 'NONCE_SALT' ) ? NONCE_SALT : '';
		$master = $auth . '|' . $secure . '|' . $salt . '|' . ABSPATH;

		return array(
			'enc_key' => hash_hmac( 'sha256', 'sl-vault-aes-256-gcm-v1', $master, true ),
			'mac_key' => hash_hmac( 'sha256', 'sl-vault-integrity-hmac-v1', $master, true ),
		);
	}

	/**
	 * Encrypt an associative array into base64 JSON envelope using AES-256-GCM.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function encrypt_payload( array $data ): string {
		$plaintext = wp_json_encode( $data );
		if ( false === $plaintext ) {
			throw new RuntimeException( 'Failed to serialize vault payload.' );
		}

		$keys = self::derive_keys();

		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$cipher = openssl_encrypt( $plaintext, 'aes-256-gcm', $keys['enc_key'], OPENSSL_RAW_DATA, $iv, $tag, 'sponsor-ledger-v1', 16 );
			if ( false === $cipher ) {
				throw new RuntimeException( 'OpenSSL encryption failed.' );
			}
			return wp_json_encode(
				array(
					'v'      => 1,
					'alg'    => 'aes-256-gcm',
					'iv'     => base64_encode( $iv ),
					'tag'    => base64_encode( $tag ),
					'cipher' => base64_encode( $cipher ),
				)
			);
		}

		// Fallback: AES-256-CBC + HMAC-SHA256 (Encrypt-then-MAC)
		$iv = random_bytes( 16 );
		$cipher = openssl_encrypt( $plaintext, 'aes-256-cbc', $keys['enc_key'], OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			throw new RuntimeException( 'OpenSSL CBC encryption failed.' );
		}
		$hmac = hash_hmac( 'sha256', $iv . $cipher, $keys['mac_key'], true );
		return wp_json_encode(
			array(
				'v'      => 1,
				'alg'    => 'aes-256-cbc-hmac',
				'iv'     => base64_encode( $iv ),
				'mac'    => base64_encode( $hmac ),
				'cipher' => base64_encode( $cipher ),
			)
		);
	}

	/**
	 * Decrypt vault payload stored in wp_options.
	 *
	 * @return array{ok: bool, data: array<string, mixed>, error: string}
	 */
	private static function decrypt_payload( string $raw ): array {
		if ( $raw === '' ) {
			return array(
				'ok'    => true,
				'data'  => array(),
				'error' => '',
			);
		}

		$env = json_decode( $raw, true );
		if ( ! is_array( $env ) || empty( $env['alg'] ) || empty( $env['iv'] ) || empty( $env['cipher'] ) ) {
			return array(
				'ok'    => false,
				'data'  => array(),
				'error' => '加密保险库结构损坏或被非授权修改。',
			);
		}

		$keys   = self::derive_keys();
		$iv     = base64_decode( (string) $env['iv'], true );
		$cipher = base64_decode( (string) $env['cipher'], true );
		if ( false === $iv || false === $cipher ) {
			return array(
				'ok'    => false,
				'data'  => array(),
				'error' => '加密保险库编码异常。',
			);
		}

		$plaintext = false;
		if ( 'aes-256-gcm' === $env['alg'] ) {
			$tag = isset( $env['tag'] ) ? base64_decode( (string) $env['tag'], true ) : false;
			if ( false === $tag || strlen( $tag ) !== 16 ) {
				return array(
					'ok'    => false,
					'data'  => array(),
					'error' => 'GCM 认证标签缺失或无效。',
				);
			}
			$plaintext = openssl_decrypt( $cipher, 'aes-256-gcm', $keys['enc_key'], OPENSSL_RAW_DATA, $iv, $tag, 'sponsor-ledger-v1' );
		} elseif ( 'aes-256-cbc-hmac' === $env['alg'] ) {
			$mac = isset( $env['mac'] ) ? base64_decode( (string) $env['mac'], true ) : false;
			$calc = hash_hmac( 'sha256', $iv . $cipher, $keys['mac_key'], true );
			if ( false === $mac || ! hash_equals( $calc, $mac ) ) {
				return array(
					'ok'    => false,
					'data'  => array(),
					'error' => 'HMAC 校验失败，密文可能已被篡改。',
				);
			}
			$plaintext = openssl_decrypt( $cipher, 'aes-256-cbc', $keys['enc_key'], OPENSSL_RAW_DATA, $iv );
		} else {
			return array(
				'ok'    => false,
				'data'  => array(),
				'error' => '不支持的加密算法标识。',
			);
		}

		if ( false === $plaintext ) {
			return array(
				'ok'    => false,
				'data'  => array(),
				'error' => '解密失败：密文可能被篡改，或站点 wp-config.php Salt 密钥已变更。',
			);
		}

		$data = json_decode( $plaintext, true );
		if ( ! is_array( $data ) ) {
			return array(
				'ok'    => false,
				'data'  => array(),
				'error' => '解密后的配置 JSON 无法解析。',
			);
		}

		return array(
			'ok'    => true,
			'data'  => $data,
			'error' => '',
		);
	}

	/**
	 * Compute HMAC-SHA256 integrity seal of the DB vault data.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function compute_seal( array $data ): string {
		ksort( $data );
		$keys = self::derive_keys();
		$json = (string) wp_json_encode( $data );
		return hash_hmac( 'sha256', $json, $keys['mac_key'] );
	}

	/**
	 * Get non-sensitive display/UI settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_public_settings(): array {
		$defaults = array(
			'page_title'          => '支持我们',
			'page_subtitle'       => '每一份心意，都会被认真记录于此，用于维持站点的长期内容更新与服务器开支。',
			'thank_you_note'      => '衷心感谢以下每一位支持者。无论署名与否，你的鼓励都是我们持续创作的动力。',
			'amount_presets'      => array( 10, 28, 66, 128 ),
			'min_amount'          => 1.00,
			'max_amount'          => 10000.00,
			'default_gateway'     => 'alipay_f2f',
			'order_subject'       => '站点支持与打赏',
			'delete_on_uninstall' => 0,
		);
		$stored = get_option( self::OPTION_PUBLIC, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), $defaults );
	}

	/**
	 * Get vault metadata (lock status, integrity seal, updated timestamp).
	 *
	 * @return array<string, mixed>
	 */
	public static function get_meta(): array {
		$defaults = array(
			'config_locked' => 0,
			'seal'          => '',
			'updated_at'    => '',
			'updated_by'    => 0,
			'updated_ip'    => '',
		);
		$stored = get_option( self::OPTION_META, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), $defaults );
	}

	/**
	 * Verify integrity of the stored vault (if any DB secrets exist).
	 *
	 * @return array{ok: bool, mode: string, message: string, fingerprint: string}
	 */
	public static function verify_integrity(): array {
		$raw = (string) get_option( self::OPTION_VAULT, '' );
		$meta = self::get_meta();

		// Pure wp-config mode check.
		$all_const = self::all_active_keys_from_constants();

		if ( $raw === '' ) {
			return array(
				'ok'          => true,
				'mode'        => $all_const ? 'wp_config_only' : 'unconfigured',
				'message'     => $all_const ? '关键凭据由 wp-config.php 常量只读锁定，未落盘数据库。' : '尚未在数据库写入加密凭据。',
				'fingerprint' => self::get_config_fingerprint(),
			);
		}

		$dec = self::decrypt_payload( $raw );
		if ( ! $dec['ok'] ) {
			return array(
				'ok'          => false,
				'mode'        => 'tampered',
				'message'     => $dec['error'],
				'fingerprint' => 'INVALID',
			);
		}

		if ( empty( $meta['seal'] ) ) {
			return array(
				'ok'          => false,
				'mode'        => 'missing_seal',
				'message'     => '检测到数据库存在密钥但缺失 HMAC 完整性封印，已触发熔断保护。',
				'fingerprint' => 'UNSEALED',
			);
		}

		$expected = self::compute_seal( $dec['data'] );
		if ( ! hash_equals( $expected, (string) $meta['seal'] ) ) {
			return array(
				'ok'          => false,
				'mode'        => 'seal_mismatch',
				'message'     => '数据库加密配置与 HMAC 封印不匹配，疑似被直接篡改，已暂停收款下单。',
				'fingerprint' => 'MISMATCH',
			);
		}

		return array(
			'ok'          => true,
			'mode'        => $all_const ? 'wp_config_locked' : 'db_sealed',
			'message'     => $all_const ? 'wp-config.php 常量只读生效且保险库完整性校验通过。' : 'AES-256-GCM 加密与 HMAC-SHA256 完整性校验正常。',
			'fingerprint' => self::get_config_fingerprint(),
		);
	}

	/**
	 * Read effective gateway credentials (wp-config constants override DB values).
	 * NEVER expose the returned array directly to frontend or logs.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_effective_credentials(): array {
		$defaults = array(
			'alipay_enabled'           => 0,
			'alipay_app_id'            => '',
			'alipay_private_key'       => '',
			'alipay_public_key'        => '',
			'alipay_sandbox'           => 0,

			'xiaodou_enabled'          => 0,
			'xiaodou_mode'             => 'epay',
			'xiaodou_gateway_url'      => '',
			'xiaodou_pid'              => '',
			'xiaodou_key'              => '',
			'xiaodou_app_id'           => '',
			'xiaodou_kid'              => '',
			'xiaodou_merchant_privkey' => '',
			'xiaodou_platform_pubkey'  => '',
			'xiaodou_channel_type'     => 'all',

			'yifut_enabled'            => 0,
			'yifut_mode'               => 'v2',
			'yifut_gateway_url'        => 'https://www.yifut.com',
			'yifut_pid'                => '',
			'yifut_key'                => '',
			'yifut_merchant_privkey'   => '',
			'yifut_platform_pubkey'    => '',
			'yifut_channel_type'       => 'all',
		);

		$db_data = array();
		$raw = (string) get_option( self::OPTION_VAULT, '' );
		if ( $raw !== '' ) {
			$dec = self::decrypt_payload( $raw );
			if ( $dec['ok'] ) {
				$db_data = $dec['data'];
			}
		}

		$merged = wp_parse_args( $db_data, $defaults );

		// Constants strictly override database values (read-only immunity against DB tampering).
		foreach ( self::constant_map() as $field => $const_name ) {
			if ( defined( $const_name ) ) {
				$merged[ $field ] = constant( $const_name );
			}
		}

		return $merged;
	}

	/**
	 * Check whether any active payment credentials come from wp-config constants.
	 */
	private static function all_active_keys_from_constants(): bool {
		return (
			defined( 'SL_ALIPAY_PRIVATE_KEY' ) && defined( 'SL_ALIPAY_APP_ID' )
		) || (
			defined( 'SL_XIAODOU_KEY' ) && defined( 'SL_XIAODOU_PID' )
		) || (
			defined( 'SL_XIAODOU_MERCHANT_PRIVATE_KEY' ) && defined( 'SL_XIAODOU_APP_ID' )
		);
	}

	/**
	 * Return a safe short SHA-256 fingerprint of the current effective recipient config.
	 */
	public static function get_config_fingerprint(): string {
		$c = self::get_effective_credentials();
		$summary = implode(
			'|',
			array(
				(string) ( $c['alipay_app_id'] ?? '' ),
				hash( 'sha256', (string) ( $c['alipay_private_key'] ?? '' ) ),
				(string) ( $c['xiaodou_mode'] ?? '' ),
				(string) ( $c['xiaodou_gateway_url'] ?? '' ),
				(string) ( $c['xiaodou_pid'] ?? '' ),
				hash( 'sha256', (string) ( $c['xiaodou_key'] ?? '' ) ),
				(string) ( $c['xiaodou_app_id'] ?? '' ),
				hash( 'sha256', (string) ( $c['xiaodou_merchant_privkey'] ?? '' ) ),
				(string) ( $c['yifut_mode'] ?? '' ),
				(string) ( $c['yifut_gateway_url'] ?? '' ),
				(string) ( $c['yifut_pid'] ?? '' ),
				hash( 'sha256', (string) ( $c['yifut_key'] ?? '' ) ),
				hash( 'sha256', (string) ( $c['yifut_merchant_privkey'] ?? '' ) ),
			)
		);
		return strtoupper( substr( hash( 'sha256', $summary ), 0, 12 ) );
	}

	/**
	 * Masked fingerprint for a single secret value (for admin UI display only).
	 */
	public static function mask_secret( string $value ): string {
		$value = trim( $value );
		if ( $value === '' ) {
			return '';
		}
		$fp = strtoupper( substr( hash( 'sha256', $value ), 0, 8 ) );
		return '已安全存储（指纹 ' . $fp . '）';
	}

	/**
	 * Save updated credentials into the encrypted vault with HMAC seal.
	 *
	 * @param array<string, mixed> $new_values Only non-locked fields. Blank secrets preserve existing value.
	 * @return array{ok: bool, message: string}
	 */
	public static function save_credentials( array $new_values, array $clear_secrets = array() ): array {
		$raw = (string) get_option( self::OPTION_VAULT, '' );
		$current = array();
		if ( $raw !== '' ) {
			$dec = self::decrypt_payload( $raw );
			if ( $dec['ok'] ) {
				$current = $dec['data'];
			}
		}

		$secret_fields = array(
			'alipay_private_key',
			'alipay_public_key',
			'xiaodou_key',
			'xiaodou_merchant_privkey',
			'xiaodou_platform_pubkey',
			'yifut_key',
			'yifut_merchant_privkey',
			'yifut_platform_pubkey',
		);

		$updated_fields = array();

		foreach ( self::constant_map() as $field => $const_name ) {
			// Locked by wp-config.php — never write into DB.
			if ( defined( $const_name ) ) {
				continue;
			}
			if ( ! array_key_exists( $field, $new_values ) ) {
				continue;
			}

			if ( in_array( $field, $secret_fields, true ) ) {
				$val = trim( (string) $new_values[ $field ] );
				if ( in_array( $field, $clear_secrets, true ) ) {
					$current[ $field ] = '';
					$updated_fields[]  = $field . '(cleared)';
				} elseif ( $val !== '' ) {
					$current[ $field ] = self::normalize_pem_or_value( $field, $val );
					$updated_fields[]  = $field . '(rotated)';
				}
			} elseif ( in_array( $field, array( 'alipay_enabled', 'alipay_sandbox', 'xiaodou_enabled', 'yifut_enabled' ), true ) ) {
				$current[ $field ] = empty( $new_values[ $field ] ) ? 0 : 1;
				$updated_fields[]  = $field;
			} elseif ( in_array( $field, array( 'xiaodou_gateway_url', 'yifut_gateway_url' ), true ) ) {
				$url = esc_url_raw( trim( (string) $new_values[ $field ] ), array( 'https', 'http' ) );
				$current[ $field ] = rtrim( $url, '/' );
				$updated_fields[]  = $field;
			} elseif ( 'xiaodou_mode' === $field ) {
				$mode = (string) $new_values[ $field ];
				$current[ $field ] = in_array( $mode, array( 'epay', 'openapi_v1' ), true ) ? $mode : 'epay';
				$updated_fields[]  = $field;
			} elseif ( 'yifut_mode' === $field ) {
				$mode = (string) $new_values[ $field ];
				$current[ $field ] = in_array( $mode, array( 'v2', 'v1' ), true ) ? $mode : 'v2';
				$updated_fields[]  = $field;
			} elseif ( in_array( $field, array( 'xiaodou_channel_type', 'yifut_channel_type' ), true ) ) {
				$ch = (string) $new_values[ $field ];
				$current[ $field ] = in_array( $ch, array( 'all', 'alipay', 'wxpay' ), true ) ? $ch : 'all';
				$updated_fields[]  = $field;
			} else {
				$current[ $field ] = sanitize_text_field( trim( (string) $new_values[ $field ] ) );
				$updated_fields[]  = $field;
			}
		}

		try {
			$encrypted = self::encrypt_payload( $current );
		} catch ( Throwable $e ) {
			return array(
				'ok'      => false,
				'message' => '加密保存失败：' . $e->getMessage(),
			);
		}

		$seal = self::compute_seal( $current );
		$meta = self::get_meta();
		$meta['seal']       = $seal;
		$meta['updated_at'] = current_time( 'mysql' );
		$meta['updated_by'] = get_current_user_id();
		$meta['updated_ip'] = self::get_client_ip();

		update_option( self::OPTION_VAULT, $encrypted, false );
		update_option( self::OPTION_META, $meta, false );

		SL_DB::log_audit(
			'credentials_updated',
			'管理员更新了加密支付配置字段：' . ( empty( $updated_fields ) ? '无变更' : implode( ', ', $updated_fields ) )
		);

		return array(
			'ok'      => true,
			'message' => '支付凭据已使用 AES-256-GCM 加密并写入 HMAC 完整性封印。',
		);
	}

	/**
	 * Toggle config lock state.
	 */
	public static function set_config_lock( bool $locked ): void {
		$meta = self::get_meta();
		$meta['config_locked'] = $locked ? 1 : 0;
		$meta['updated_at']    = current_time( 'mysql' );
		$meta['updated_by']    = get_current_user_id();
		$meta['updated_ip']    = self::get_client_ip();
		update_option( self::OPTION_META, $meta, false );

		SL_DB::log_audit(
			$locked ? 'vault_locked' : 'vault_unlocked',
			$locked ? '管理员已锁定支付配置保险库。' : '管理员已通过密码验证解锁支付配置保险库。'
		);
	}

	/**
	 * Return list of enabled & properly configured gateways for frontend selector.
	 * Contains zero secrets.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function get_available_gateways_for_frontend(): array {
		$c = self::get_effective_credentials();
		$list = array();

		if ( ! empty( $c['alipay_enabled'] ) && ! empty( $c['alipay_app_id'] ) && ! empty( $c['alipay_private_key'] ) && ! empty( $c['alipay_public_key'] ) ) {
			$list[] = array(
				'id'    => 'alipay_f2f',
				'label' => '支付宝当面付',
				'hint'  => '支付宝官方',
			);
		}

		$xd_ready = false;
		if ( ! empty( $c['xiaodou_enabled'] ) && ! empty( $c['xiaodou_gateway_url'] ) ) {
			if ( ( $c['xiaodou_mode'] ?? 'epay' ) === 'openapi_v1' ) {
				$xd_ready = ! empty( $c['xiaodou_app_id'] ) && ! empty( $c['xiaodou_kid'] ) && ! empty( $c['xiaodou_merchant_privkey'] ) && ! empty( $c['xiaodou_platform_pubkey'] );
			} else {
				$xd_ready = ! empty( $c['xiaodou_pid'] ) && ! empty( $c['xiaodou_key'] );
			}
		}

		if ( $xd_ready ) {
			$ch = (string) ( $c['xiaodou_channel_type'] ?? 'all' );
			if ( 'wxpay' === $ch || 'all' === $ch ) {
				$list[] = array(
					'id'    => 'xiaodou_wxpay',
					'label' => '微信',
					'hint'  => '小豆支付',
				);
			}
			if ( 'alipay' === $ch || 'all' === $ch ) {
				$list[] = array(
					'id'    => 'xiaodou_alipay',
					'label' => '支付宝',
					'hint'  => '小豆支付',
				);
			}
		}

		$yf_ready = false;
		if ( ! empty( $c['yifut_enabled'] ) && ! empty( $c['yifut_pid'] ) ) {
			if ( ( $c['yifut_mode'] ?? 'v2' ) === 'v1' ) {
				$yf_ready = ! empty( $c['yifut_key'] );
			} else {
				$yf_ready = ! empty( $c['yifut_merchant_privkey'] ) && ! empty( $c['yifut_platform_pubkey'] );
			}
		}

		if ( $yf_ready ) {
			$ch = (string) ( $c['yifut_channel_type'] ?? 'all' );
			if ( 'wxpay' === $ch || 'all' === $ch ) {
				$list[] = array(
					'id'    => 'yifut_wxpay',
					'label' => '微信',
					'hint'  => '易付通',
				);
			}
			if ( 'alipay' === $ch || 'all' === $ch ) {
				$list[] = array(
					'id'    => 'yifut_alipay',
					'label' => '支付宝',
					'hint'  => '易付通',
				);
			}
		}

		return $list;
	}

	/**
	 * Normalize PEM key content (accepts raw base64 or full PEM headers).
	 */
	private static function normalize_pem_or_value( string $field, string $val ): string {
		$val = str_replace( array( "\r\n", "\r" ), "\n", trim( $val ) );
		return $val;
	}

	/**
	 * Format a raw base64 or PEM RSA private/public key cleanly for OpenSSL.
	 */
	public static function format_pem_key( string $key, string $type = 'PRIVATE' ): string {
		$key = trim( $key );
		if ( strpos( $key, '-----BEGIN' ) !== false ) {
			return $key;
		}
		$clean = preg_replace( '/\s+/', '', $key );
		$wrapped = wordwrap( (string) $clean, 64, "\n", true );
		if ( 'PUBLIC' === strtoupper( $type ) ) {
			return "-----BEGIN PUBLIC KEY-----\n{$wrapped}\n-----END PUBLIC KEY-----";
		}
		return "-----BEGIN PRIVATE KEY-----\n{$wrapped}\n-----END PRIVATE KEY-----";
	}

	/**
	 * Get client IP safely for audit logs.
	 */
	public static function get_client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}
}
