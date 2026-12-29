<?php
/**
 * Sponsor & Thank-You Wall template.
 * Shortcode: [wp_sponsor_wall]
 *
 * @var string $page_title
 * @var string $page_subtitle
 * @var array  $settings
 * @var array  $gateways
 * @var array  $integrity
 * @var bool   $is_logged_in
 * @var string $current_user_name
 * @var array  $presets
 * @var int    $per_page
 * @var array  $stats
 * @var array  $initial_list
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$default_amount = ! empty( $presets[1] ) ? $presets[1] : ( $presets[0] ?? 28 );
$default_gw     = ! empty( $gateways[0]['id'] ) ? (string) $gateways[0]['id'] : 'alipay_f2f';

if ( ! function_exists( 'sl_render_gateway_logo' ) ) {
	function sl_render_gateway_logo( string $gateway_id ): string {
		if ( false !== strpos( $gateway_id, 'wxpay' ) || false !== strpos( $gateway_id, 'wechat' ) ) {
			// Official WeChat Pay green speech-bubble emblem.
			return '<svg class="sl-brand-logo" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">'
				. '<rect width="24" height="24" rx="5" fill="#07C160"/>'
				. '<path fill="#FFFFFF" d="M18.92 10.67c0-2.64-2.68-4.78-5.98-4.78s-5.98 2.14-5.98 4.78c0 1.44.8 2.73 2.06 3.6l-.52 1.56 1.81-.92c.83.24 1.72.37 2.63.37.24 0 .48-.01.71-.03-.16-.48-.25-.99-.25-1.52 0-2.61 2.4-4.72 5.36-4.72.06 0 .11 0 .16.01v-.35zm-8.02-.88a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5zm4.09 0a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5z"/>'
				. '<path fill="#FFFFFF" d="M21 15.17c0-2.09-2.06-3.79-4.61-3.79s-4.61 1.7-4.61 3.79 2.06 3.79 4.61 3.79c.7 0 1.37-.11 1.98-.3l1.43.73-.41-1.24c.99-.69 1.61-1.72 1.61-2.98zm-6.12-.66a.58.58 0 1 1 0-1.16.58.58 0 0 1 0 1.16zm3.05 0a.58.58 0 1 1 0-1.16.58.58 0 0 1 0 1.16z"/>'
				. '</svg>';
		}
		// Official Alipay blue square emblem.
		return '<svg class="sl-brand-logo" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">'
			. '<rect width="24" height="24" rx="5" fill="#1677FF"/>'
			. '<path fill="#FFFFFF" d="M19.55 15.84c-2.06-.78-4.18-1.66-5.26-2.12a15.3 15.3 0 0 0 1.65-3.82h-3.42V8.62h4.14V7.65h-4.14V5.4h-1.8c-.21 0-.21.22-.21.22v2.03H6.4v.97h4.11v1.28H7.12v.92h6.8c-.26.86-.66 1.66-1.16 2.38-1.46-.53-3.09-1-4.38-1-2.41 0-3.38 1.24-3.38 2.48 0 1.48 1.32 2.52 3.32 2.52 1.88 0 3.4-.94 4.61-2.34 1.38.67 3.87 1.72 6.62 2.75v-1.77zm-11.09.45c-1.41 0-2.03-.67-2.03-1.43 0-.69.67-1.35 1.89-1.35 1.1 0 2.34.43 3.55.98-1.01 1.12-2.19 1.8-3.41 1.8z"/>'
			. '</svg>';
	}
}
?>
<div class="sl-root" id="sl-sponsor-root" data-active-gateway="<?php echo esc_attr( $default_gw ); ?>">
	<header class="sl-header">
		<div class="sl-header-icon" aria-hidden="true">
			<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
				<path d="M18 8h1a4 4 0 0 1 0 8h-1"/>
				<path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/>
				<line x1="6" y1="1" x2="6" y2="4"/>
				<line x1="10" y1="1" x2="10" y2="4"/>
				<line x1="14" y1="1" x2="14" y2="4"/>
			</svg>
		</div>
		<div>
			<h2 class="sl-title"><?php echo esc_html( $page_title ); ?></h2>
			<p class="sl-subtitle"><?php echo esc_html( $page_subtitle ); ?></p>
		</div>
	</header>

	<div class="sl-layout">
		<!-- Left: Payment Form -->
		<section class="sl-card sl-form-card" aria-label="发起打赏">
			<?php if ( empty( $integrity['ok'] ) ) : ?>
				<div class="sl-alert sl-alert-error">
					<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/></svg>
					<span>支付通道当前处于安全保护状态，暂停受理新订单。</span>
				</div>
			<?php endif; ?>

			<div class="sl-block">
				<div class="sl-block-label">
					<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M9.5 9h5M9.5 12h5M12 9v7M10 6.5l2 2.5 2-2.5"/></svg>
					<span>选择金额</span>
				</div>
				<div class="sl-amount-grid" role="group" aria-label="预设金额">
					<?php foreach ( $presets as $amt ) : ?>
						<?php $is_def = ( (float) $amt === (float) $default_amount ); ?>
						<button type="button"
							class="sl-amount-btn<?php echo $is_def ? ' is-selected' : ''; ?>"
							data-amount="<?php echo esc_attr( (string) $amt ); ?>">
							<span class="sl-rmb">¥</span><?php echo esc_html( floor( $amt ) == $amt ? (string) (int) $amt : number_format( $amt, 2, '.', '' ) ); ?>
						</button>
					<?php endforeach; ?>
				</div>
				<div class="sl-custom-wrap">
					<span class="sl-custom-prefix">¥</span>
					<input type="number"
						id="sl-custom-amount-input"
						step="0.01"
						min="<?php echo esc_attr( (string) ( $settings['min_amount'] ?? 1 ) ); ?>"
						max="<?php echo esc_attr( (string) ( $settings['max_amount'] ?? 10000 ) ); ?>"
						placeholder="自定义金额"
						aria-label="自定义打赏金额" />
				</div>
			</div>

			<div class="sl-block">
				<div class="sl-block-label-row">
					<div class="sl-block-label">
						<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
						<span>署名方式</span>
					</div>
					<?php if ( $is_logged_in ) : ?>
						<span class="sl-user-badge">
							<svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
							<?php echo esc_html( $current_user_name ); ?>
						</span>
					<?php else : ?>
						<a class="sl-login-link" href="<?php echo esc_url( wp_login_url( get_permalink() ?: home_url( '/' ) ) ); ?>">
							登录使用用户名
							<svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 18l6-6-6-6"/></svg>
						</a>
					<?php endif; ?>
				</div>

				<label class="sl-anon-box">
					<input type="checkbox" id="sl-anonymous-toggle" <?php checked( ! $is_logged_in ); ?> />
					<svg class="sl-anon-icon" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
					<span><?php echo $is_logged_in ? '匿名打赏（不展示登录账号）' : '匿名或自定义昵称'; ?></span>
				</label>

				<div class="sl-nickname-wrap" id="sl-nickname-wrap" <?php echo $is_logged_in ? 'hidden' : ''; ?>>
					<input type="text"
						id="sl-nickname-input"
						maxlength="24"
						placeholder="自定义昵称（留空显示“匿名支持者”）"
						autocomplete="nickname" />
				</div>
			</div>

			<div class="sl-block">
				<label class="sl-block-label" for="sl-message-input">
					<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
					<span>留言 <em class="sl-opt">选填</em></span>
				</label>
				<textarea id="sl-message-input" rows="2" maxlength="120" placeholder="留句话吧，会和金额一起显示在右侧名单里"></textarea>
			</div>

			<div class="sl-block">
				<div class="sl-block-label">
					<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
					<span>赞赏渠道</span>
				</div>
				<?php if ( empty( $gateways ) ) : ?>
					<div class="sl-alert">后台暂未启用任何赞赏渠道。</div>
				<?php else : ?>
					<div class="sl-gateway-grid" role="radiogroup" aria-label="赞赏渠道">
						<?php foreach ( $gateways as $i => $gw ) : ?>
							<button type="button"
								class="sl-gateway-btn<?php echo 0 === $i ? ' is-selected' : ''; ?>"
								data-gateway="<?php echo esc_attr( $gw['id'] ); ?>">
								<?php echo sl_render_gateway_logo( (string) $gw['id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<span class="sl-gw-text">
									<span class="sl-gw-name"><?php echo esc_html( $gw['label'] ); ?></span>
									<?php if ( ! empty( $gw['hint'] ) ) : ?><span class="sl-gw-sub"><?php echo esc_html( $gw['hint'] ); ?></span><?php endif; ?>
									
								</span>
								<svg class="sl-gw-check" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.6"><polyline points="20 6 9 17 4 12"/></svg>
							</button>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>

			<div class="sl-submit-area">
				<button type="button"
					id="sl-submit-btn"
					class="sl-submit-btn"
					<?php disabled( empty( $gateways ) || empty( $integrity['ok'] ) ); ?>>
					<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM18 14h3M14 18v3"/></svg>
					<span>立即支持</span>
					<strong id="sl-btn-amount">¥<?php echo esc_html( number_format( (float) $default_amount, 2, '.', '' ) ); ?></strong>
				</button>
				<p class="sl-form-error" id="sl-form-error" role="alert" hidden></p>
				<p class="sl-security-note">
					<svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>
					<span>接口直连验签 · 二维码本地生成 · 支付后自动上榜</span>
				</p>
			</div>
		</section>

		<!-- Right: Supporters Wall -->
		<section class="sl-card sl-wall-card" aria-label="感谢名单">
			<div class="sl-wall-top">
				<div class="sl-wall-stats">
					<div class="sl-stat-pill">
						<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
						<strong id="sl-stat-count"><?php echo esc_html( (string) $stats['count'] ); ?></strong>
						<span>位支持者</span>
					</div>
					<div class="sl-stat-pill is-highlight">
						<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78L12 21.23l8.84-8.84a5.5 5.5 0 0 0 0-7.78z"/></svg>
						<strong id="sl-stat-total">¥<?php echo esc_html( $stats['total_amount'] ); ?></strong>
						<span>累计金额</span>
					</div>
				</div>

				<div class="sl-sort-group" role="tablist" aria-label="排序方式">
					<button type="button" class="sl-sort-btn is-active" data-sort="newest">
						<svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/></svg>
						最新
					</button>
					<button type="button" class="sl-sort-btn" data-sort="amount">
						<svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6M18 9h1.5a2.5 2.5 0 0 0 0-5H18M4 22h16M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22M18 2H6v7a6 6 0 0 0 12 0V2z"/></svg>
						金额
					</button>
				</div>
			</div>

			<?php if ( ! empty( $settings['thank_you_note'] ) ) : ?>
				<p class="sl-wall-note"><?php echo esc_html( (string) $settings['thank_you_note'] ); ?></p>
			<?php endif; ?>

			<ol class="sl-ledger-list" id="sl-ledger-list">
				<?php if ( empty( $initial_list['items'] ) ) : ?>
					<li class="sl-empty-state">暂时还没有记录，来当第一个吧。</li>
				<?php else : ?>
					<?php foreach ( $initial_list['items'] as $item ) : ?>
						<?php
						$display_name = trim( (string) ( $item['display_name'] ?? '' ) );
						if ( $display_name === '' ) {
							$display_name = '匿名支持者';
						}
						$is_anon_row = ( (int) ( $item['user_id'] ?? 0 ) <= 0 ) || ! empty( $item['is_anonymous'] ) || in_array( $display_name, array( '匿名', '匿名支持者' ), true );
						$initial     = sl_safe_substr( $display_name, 0, 1 );
						$gw_str      = (string) $item['gateway'];
						$gw_is_wx    = false !== strpos( $gw_str, 'wxpay' );
						$gw_is_oth   = ( 'manual_other' === $gw_str );
						$avatar_url  = ( ! $is_anon_row && (int) ( $item['user_id'] ?? 0 ) > 0 && ! empty( $item['avatar_url'] ) ) ? (string) $item['avatar_url'] : '';
						?>
						<li class="sl-ledger-item">
							<div class="sl-avatar<?php echo $is_anon_row ? ' is-anon' : ''; ?>" aria-hidden="true">
								<?php if ( $is_anon_row ) : ?>
									<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
								<?php elseif ( $avatar_url !== '' ) : ?>
									<img class="sl-avatar-img" src="<?php echo esc_url( $avatar_url ); ?>" alt="" loading="lazy" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';" /><span class="sl-avatar-fallback" style="display:none;"><?php echo esc_html( $initial ); ?></span>
								<?php else : ?>
									<?php echo esc_html( $initial ); ?>
								<?php endif; ?>
							</div>
							<div class="sl-item-main">
								<div class="sl-item-meta">
									<span class="sl-donor-name"><?php echo esc_html( $display_name ); ?></span>
									<?php if ( $is_anon_row ) : ?><span class="sl-tag-anon">匿名</span><?php endif; ?>
									<span class="sl-item-date"><?php echo esc_html( $item['paid_date'] ); ?></span>
								</div>
								<?php if ( ! empty( $item['message'] ) ) : ?>
									<p class="sl-item-msg"><?php echo esc_html( $item['message'] ); ?></p>
								<?php endif; ?>
							</div>
							<div class="sl-item-right">
								<div class="sl-item-amount">¥<?php echo esc_html( $item['amount'] ); ?></div>
								<?php if ( ! $gw_is_oth ) : ?><span class="sl-item-channel <?php echo $gw_is_wx ? 'is-wx' : 'is-ali'; ?>"><?php echo $gw_is_wx ? '微信' : '支付宝'; ?></span><?php else : ?><span class="sl-item-channel is-other">其他</span><?php endif; ?>
							</div>
						</li>
					<?php endforeach; ?>
				<?php endif; ?>
			</ol>

			<div class="sl-pagination" id="sl-pagination" <?php echo ( (int) $initial_list['pages'] <= 1 ) ? 'hidden' : ''; ?>>
				<button type="button" class="sl-page-btn" id="sl-prev-page" disabled>上一页</button>
				<span class="sl-page-info" id="sl-page-info">1 / <?php echo esc_html( (string) $initial_list['pages'] ); ?></span>
				<button type="button" class="sl-page-btn" id="sl-next-page" <?php disabled( (int) $initial_list['pages'] <= 1 ); ?>>下一页</button>
			</div>
		</section>
	</div>

	<!-- Payment Modal -->
	<div class="sl-modal-backdrop" id="sl-modal" role="dialog" aria-modal="true" aria-labelledby="sl-modal-title" hidden>
		<div class="sl-modal-card">
			<button type="button" class="sl-modal-close" id="sl-modal-close" aria-label="关闭窗口">&times;</button>

			<div id="sl-modal-paying">
				<div class="sl-modal-brand" id="sl-modal-brand"></div>
				<h3 class="sl-modal-title" id="sl-modal-title">¥0.00</h3>
				<p class="sl-modal-order" id="sl-modal-order"></p>

				<div class="sl-qr-frame">
					<div id="sl-qr-container" class="sl-qr-box"></div>
				</div>

				<p class="sl-modal-status" id="sl-modal-status">请打开 App 扫码完成支付</p>
				<a id="sl-modal-paylink" class="sl-modal-paylink" href="#" target="_blank" rel="noopener noreferrer" hidden>无法扫码？点击打开收银台</a>
			</div>

			<div id="sl-modal-success" hidden>
				<div class="sl-success-icon" aria-hidden="true">
					<svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
				</div>
				<h3 class="sl-modal-title">感谢你的支持</h3>
				<p class="sl-modal-success-copy" id="sl-success-copy"></p>
				<button type="button" class="sl-submit-btn" id="sl-modal-done">完成并返回名单</button>
			</div>
		</div>
	</div>
</div>
