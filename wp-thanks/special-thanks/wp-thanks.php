<?php
/**
 * Plugin Name:       Special Thanks
 * Plugin URI:        https://github.com/nmslin/special-thanks
 * Description:       WordPress 特别鸣谢与赞赏插件，支持致谢墙展示、匿名/登录昵称、支付宝当面付、小豆支付、易付通、CSV 批量导入导出及 API 防篡改保险库。本插件由 <a href="https://www.nmsl.in" target="_blank" rel="noopener noreferrer">阴网</a> 开发制作。
 * Version:           1.2.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            阴网
 * Author URI:        https://www.nmsl.in
 * License:           GPLv2 or later
 * Text Domain:       special-thanks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SL_VERSION', '1.2.0' );
define( 'SL_PLUGIN_FILE', __FILE__ );
define( 'SL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SL_DB_VERSION', '1.0.0' );

if ( ! function_exists( 'sl_safe_substr' ) ) {
	function sl_safe_substr( string $str, int $start, ?int $length = null ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return null === $length ? mb_substr( $str, $start ) : mb_substr( $str, $start, $length );
		}
		return null === $length ? substr( $str, $start ) : substr( $str, $start, $length );
	}
}

require_once SL_PLUGIN_DIR . 'includes/class-security-vault.php';
require_once SL_PLUGIN_DIR . 'includes/class-db.php';
require_once SL_PLUGIN_DIR . 'includes/class-gateway-alipay-f2f.php';
require_once SL_PLUGIN_DIR . 'includes/class-gateway-xiaodou.php';
require_once SL_PLUGIN_DIR . 'includes/class-gateway-yifut.php';
require_once SL_PLUGIN_DIR . 'includes/class-rest-api.php';
require_once SL_PLUGIN_DIR . 'includes/class-admin.php';

final class WP_Sponsor_Ledger {

	/** @var WP_Sponsor_Ledger|null */
	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'init' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend_assets' ) );
		add_shortcode( 'wp_sponsor_wall', array( $this, 'render_shortcode' ) );

		SL_REST_API::register_hooks();

		if ( is_admin() ) {
			SL_Admin::register_hooks();
		}
	}

	public function init(): void {
		$installed_db = get_option( 'sl_db_version', '' );
		if ( $installed_db !== SL_DB_VERSION ) {
			SL_DB::create_tables();
			update_option( 'sl_db_version', SL_DB_VERSION );
		}
	}

	public function register_frontend_assets(): void {
		wp_register_style(
			'sl-frontend',
			SL_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			SL_VERSION
		);

		wp_register_script(
			'sl-qrcode',
			SL_PLUGIN_URL . 'assets/js/qrcode.min.js',
			array(),
			SL_VERSION,
			true
		);

		wp_register_script(
			'sl-frontend',
			SL_PLUGIN_URL . 'assets/js/frontend.js',
			array( 'sl-qrcode' ),
			SL_VERSION,
			true
		);
	}

	/**
	 * Render [wp_sponsor_wall] shortcode.
	 *
	 * @param array<string, mixed> $atts
	 */
	public function render_shortcode( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'title'    => '',
				'subtitle' => '',
				'per_page' => 12,
			),
			(array) $atts,
			'wp_sponsor_wall'
		);

		wp_enqueue_style( 'sl-frontend' );
		wp_enqueue_script( 'sl-qrcode' );
		wp_enqueue_script( 'sl-frontend' );

		$settings = SL_Security_Vault::get_public_settings();
		$gateways = SL_Security_Vault::get_available_gateways_for_frontend();
		$integrity = SL_Security_Vault::verify_integrity();

		$current_user_name = '';
		$is_logged_in = is_user_logged_in();
		if ( $is_logged_in ) {
			$u = wp_get_current_user();
			$current_user_name = $u->display_name ? $u->display_name : $u->user_login;
		}

		$presets = array();
		if ( ! empty( $settings['amount_presets'] ) && is_array( $settings['amount_presets'] ) ) {
			foreach ( $settings['amount_presets'] as $val ) {
				$num = round( (float) $val, 2 );
				if ( $num >= 0.01 && $num <= 100000 ) {
					$presets[] = $num;
				}
			}
		}
		if ( empty( $presets ) ) {
			$presets = array( 10, 28, 66, 128 );
		}

		$per_page = max( 1, min( 50, (int) $atts['per_page'] ) );
		$stats    = SL_DB::get_summary_stats();
		$initial_list = SL_DB::get_paid_orders( 1, $per_page, 'newest' );

		wp_localize_script(
			'sl-frontend',
			'SLConfig',
			array(
				'restUrl'      => esc_url_raw( rest_url( 'sponsor-ledger/v1' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'isLoggedIn'   => $is_logged_in,
				'userName'     => $current_user_name,
				'minAmount'    => (float) ( $settings['min_amount'] ?? 1.00 ),
				'maxAmount'    => (float) ( $settings['max_amount'] ?? 50000.00 ),
				'perPage'      => $per_page,
				'currency'     => '¥',
				'gateways'     => $gateways,
				'integrityOk'  => (bool) $integrity['ok'],
				'strings'      => array(
					'anonymous'      => '匿名支持者',
					'creating'       => '正在生成支付订单...',
					'waitingPay'     => '请使用对应 App 扫码完成支付',
					'paidSuccess'    => '感谢你的支持，款项已确认入账',
					'orderExpired'   => '订单已过期，请重新发起',
					'orderClosed'    => '订单已关闭',
					'networkError'   => '网络请求失败，请稍后重试',
					'amountInvalid'  => '请输入有效的打赏金额',
					'noGateway'      => '当前暂未开放可用的支付通道',
				),
			)
		);

		$page_title    = $atts['title'] !== '' ? sanitize_text_field( $atts['title'] ) : ( $settings['page_title'] ?? '支持我们' );
		$page_subtitle = $atts['subtitle'] !== '' ? sanitize_text_field( $atts['subtitle'] ) : ( $settings['page_subtitle'] ?? '每一份心意，都会被认真记录于此，用于维持站点的长期内容更新与服务器开支。' );

		ob_start();
		include SL_PLUGIN_DIR . 'templates/sponsor-page.php';
		return (string) ob_get_clean();
	}

	public static function activate(): void {
		SL_DB::create_tables();
		update_option( 'sl_db_version', SL_DB_VERSION );

		if ( false === get_option( 'sl_public_settings', false ) ) {
			add_option(
				'sl_public_settings',
				array(
					'page_title'       => '支持我们',
					'page_subtitle'    => '每一份心意，都会被认真记录于此，用于维持站点的长期内容更新与服务器开支。',
					'thank_you_note'   => '衷心感谢以下每一位支持者。无论署名与否，你的鼓励都是我们持续创作的动力。',
					'amount_presets'   => array( 10, 28, 66, 128 ),
					'min_amount'       => 1.00,
					'max_amount'       => 10000.00,
					'default_gateway'  => 'alipay_f2f',
					'order_subject'    => '站点支持与打赏',
					'delete_on_uninstall' => 0,
				),
				'',
				false
			);
		}
	}
}

register_activation_hook( __FILE__, array( 'WP_Sponsor_Ledger', 'activate' ) );
WP_Sponsor_Ledger::instance();
