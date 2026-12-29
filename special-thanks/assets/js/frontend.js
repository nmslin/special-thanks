(function () {
	'use strict';

	if (typeof SLConfig === 'undefined') return;

	var root = document.getElementById('sl-sponsor-root');
	if (!root) return;

	var state = {
		amount: 0,
		gateway: '',
		sort: 'newest',
		page: 1,
		pages: 1,
		pollTimer: null,
		activeOrderNo: ''
	};

	var LOGO_ALIPAY = '<svg class="sl-brand-logo" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><rect width="24" height="24" rx="5" fill="#1677FF"/><path fill="#FFFFFF" d="M19.55 15.84c-2.06-.78-4.18-1.66-5.26-2.12a15.3 15.3 0 0 0 1.65-3.82h-3.42V8.62h4.14V7.65h-4.14V5.4h-1.8c-.21 0-.21.22-.21.22v2.03H6.4v.97h4.11v1.28H7.12v.92h6.8c-.26.86-.66 1.66-1.16 2.38-1.46-.53-3.09-1-4.38-1-2.41 0-3.38 1.24-3.38 2.48 0 1.48 1.32 2.52 3.32 2.52 1.88 0 3.4-.94 4.61-2.34 1.38.67 3.87 1.72 6.62 2.75v-1.77zm-11.09.45c-1.41 0-2.03-.67-2.03-1.43 0-.69.67-1.35 1.89-1.35 1.1 0 2.34.43 3.55.98-1.01 1.12-2.19 1.8-3.41 1.8z"/></svg>';
	var LOGO_WXPAY = '<svg class="sl-brand-logo" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><rect width="24" height="24" rx="5" fill="#07C160"/><path fill="#FFFFFF" d="M18.92 10.67c0-2.64-2.68-4.78-5.98-4.78s-5.98 2.14-5.98 4.78c0 1.44.8 2.73 2.06 3.6l-.52 1.56 1.81-.92c.83.24 1.72.37 2.63.37.24 0 .48-.01.71-.03-.16-.48-.25-.99-.25-1.52 0-2.61 2.4-4.72 5.36-4.72.06 0 .11 0 .16.01v-.35zm-8.02-.88a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5zm4.09 0a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5z"/><path fill="#FFFFFF" d="M21 15.17c0-2.09-2.06-3.79-4.61-3.79s-4.61 1.7-4.61 3.79 2.06 3.79 4.61 3.79c.7 0 1.37-.11 1.98-.3l1.43.73-.41-1.24c.99-.69 1.61-1.72 1.61-2.98zm-6.12-.66a.58.58 0 1 1 0-1.16.58.58 0 0 1 0 1.16zm3.05 0a.58.58 0 1 1 0-1.16.58.58 0 0 1 0 1.16z"/></svg>';
	var ICON_USER = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';

	// DOM refs
	var amountBtns = root.querySelectorAll('.sl-amount-btn');
	var customInput = document.getElementById('sl-custom-amount-input');
	var anonToggle = document.getElementById('sl-anonymous-toggle');
	var nickWrap = document.getElementById('sl-nickname-wrap');
	var nickInput = document.getElementById('sl-nickname-input');
	var msgInput = document.getElementById('sl-message-input');
	var gwBtns = root.querySelectorAll('.sl-gateway-btn');
	var submitBtn = document.getElementById('sl-submit-btn');
	var btnAmount = document.getElementById('sl-btn-amount');
	var formError = document.getElementById('sl-form-error');

	var statCount = document.getElementById('sl-stat-count');
	var statTotal = document.getElementById('sl-stat-total');
	var ledgerList = document.getElementById('sl-ledger-list');
	var sortBtns = root.querySelectorAll('.sl-sort-btn');
	var pagination = document.getElementById('sl-pagination');
	var prevPageBtn = document.getElementById('sl-prev-page');
	var nextPageBtn = document.getElementById('sl-next-page');
	var pageInfo = document.getElementById('sl-page-info');

	var modal = document.getElementById('sl-modal');
	var modalClose = document.getElementById('sl-modal-close');
	var modalPaying = document.getElementById('sl-modal-paying');
	var modalSuccess = document.getElementById('sl-modal-success');
	var modalBrand = document.getElementById('sl-modal-brand');
	var modalTitle = document.getElementById('sl-modal-title');
	var modalOrder = document.getElementById('sl-modal-order');
	var qrContainer = document.getElementById('sl-qr-container');
	var modalStatus = document.getElementById('sl-modal-status');
	var modalPayLink = document.getElementById('sl-modal-paylink');
	var successCopy = document.getElementById('sl-success-copy');
	var modalDone = document.getElementById('sl-modal-done');

	function formatMoney(num) {
		var n = parseFloat(num);
		if (isNaN(n) || n <= 0) return '0.00';
		return n.toFixed(2);
	}

	function setAmount(val, fromCustom) {
		var num = parseFloat(val);
		state.amount = isNaN(num) ? 0 : Math.round(num * 100) / 100;
		if (btnAmount) {
			btnAmount.textContent = SLConfig.currency + formatMoney(state.amount);
		}
		if (!fromCustom && customInput) {
			customInput.value = '';
		}
		clearError();
	}

	function showError(msg) {
		if (!formError) return;
		formError.textContent = msg;
		formError.hidden = false;
	}

	function clearError() {
		if (!formError) return;
		formError.textContent = '';
		formError.hidden = true;
	}

	function stopPolling() {
		if (state.pollTimer) {
			clearInterval(state.pollTimer);
			state.pollTimer = null;
		}
	}

	function closeModal() {
		stopPolling();
		modal.hidden = true;
		state.activeOrderNo = '';
	}

	function escapeHtml(str) {
		var div = document.createElement('div');
		div.textContent = str == null ? '' : String(str);
		return div.innerHTML;
	}

	// Initialize defaults
	var initialAmtBtn = root.querySelector('.sl-amount-btn.is-selected');
	if (initialAmtBtn) {
		setAmount(initialAmtBtn.getAttribute('data-amount'), false);
	}
	var initialGwBtn = root.querySelector('.sl-gateway-btn.is-selected');
	if (initialGwBtn) {
		state.gateway = initialGwBtn.getAttribute('data-gateway') || '';
		root.setAttribute('data-active-gateway', state.gateway);
	}

	// Amount presets
	amountBtns.forEach(function (btn) {
		btn.addEventListener('click', function () {
			amountBtns.forEach(function (b) { b.classList.remove('is-selected'); });
			btn.classList.add('is-selected');
			setAmount(btn.getAttribute('data-amount'), false);
		});
	});

	if (customInput) {
		customInput.addEventListener('input', function () {
			amountBtns.forEach(function (b) { b.classList.remove('is-selected'); });
			setAmount(customInput.value, true);
		});
	}

	if (anonToggle && nickWrap) {
		anonToggle.addEventListener('change', function () {
			nickWrap.hidden = !anonToggle.checked;
		});
	}

	// Gateways (switches brand accent color dynamically)
	gwBtns.forEach(function (btn) {
		btn.addEventListener('click', function () {
			gwBtns.forEach(function (b) { b.classList.remove('is-selected'); });
			btn.classList.add('is-selected');
			state.gateway = btn.getAttribute('data-gateway') || '';
			root.setAttribute('data-active-gateway', state.gateway);
			clearError();
		});
	});

	if (submitBtn) {
		submitBtn.addEventListener('click', function () {
			clearError();
			if (!state.gateway) {
				showError(SLConfig.strings.noGateway);
				return;
			}
			if (state.amount < SLConfig.minAmount || state.amount > SLConfig.maxAmount) {
				showError('金额需在 ¥' + formatMoney(SLConfig.minAmount) + ' 至 ¥' + formatMoney(SLConfig.maxAmount) + ' 之间');
				return;
			}

			var isAnon = anonToggle ? !!anonToggle.checked : true;
			var nickname = (isAnon && nickInput) ? nickInput.value.trim() : '';
			var message = msgInput ? msgInput.value.trim() : '';

			submitBtn.disabled = true;
			var origLabel = submitBtn.innerHTML;
			submitBtn.textContent = SLConfig.strings.creating;

			function restoreBtn() {
				submitBtn.disabled = false;
				submitBtn.innerHTML = origLabel;
				btnAmount = document.getElementById('sl-btn-amount');
				if (btnAmount) btnAmount.textContent = SLConfig.currency + formatMoney(state.amount);
			}

			var reqUrl = SLConfig.restUrl + '/orders';
			fetch(reqUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': SLConfig.nonce
				},
				body: JSON.stringify({
					amount: state.amount,
					gateway: state.gateway,
					is_anonymous: isAnon,
					nickname: nickname,
					message: message
				})
			})
				.then(function (res) {
					return res.text().then(function (raw) {
						return { status: res.status, ok: res.ok, raw: raw };
					});
				})
				.then(function (resp) {
					restoreBtn();
					var json = null;
					try {
						json = JSON.parse(resp.raw);
					} catch (e) {
						var hint = '';
						if (resp.status === 404) {
							hint = '（REST 接口未找到，请到后台「设置 → 固定链接」改为文章名并检查伪静态）';
						} else if (resp.status === 403) {
							hint = '（请求被防火墙/安全插件或 REST API 禁用规则拦截）';
						} else if (resp.status >= 500) {
							hint = '（服务器 PHP 执行出错，请查看 PHP 错误日志或确认已开启 openssl/mbstring 扩展）';
						}
						var snippet = String(resp.raw || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120);
						showError('请求失败 [HTTP ' + resp.status + '] ' + hint + (snippet ? ' — ' + snippet : ''));
						return;
					}

					if (!json || !json.ok) {
						var code = (json && json.code) ? (' / ' + json.code) : '';
						var msg = (json && json.message) ? json.message : '接口返回异常';
						showError(msg + ' [HTTP ' + resp.status + code + ']');
						return;
					}
					openPaymentModal(json);
				})
				.catch(function (err) {
					restoreBtn();
					var reason = (err && err.message) ? err.message : '未知网络错误';
					showError('无法连接站点接口（' + reason + '）。若站点使用 HTTPS，请检查后台「设置 → 常规」地址是否为 https://。');
				});
		});
	}

	function openPaymentModal(order) {
		stopPolling();
		state.activeOrderNo = order.out_trade_no;
		var isWx = String(order.gateway || '').indexOf('wxpay') !== -1;

		if (modalBrand) {
			var isF2F = String(order.gateway || '') === 'alipay_f2f';
			modalBrand.innerHTML = isWx
				? (LOGO_WXPAY + '<span>微信</span>')
				: (LOGO_ALIPAY + '<span>' + (isF2F ? '支付宝当面付' : '支付宝') + '</span>');
		}

		modalPaying.hidden = false;
		modalSuccess.hidden = true;
		modalTitle.textContent = SLConfig.currency + order.amount;
		modalOrder.textContent = '订单号 ' + order.out_trade_no;
		modalStatus.textContent = isWx ? '请打开微信扫一扫完成支付' : '请打开支付宝扫一扫完成支付';

		qrContainer.innerHTML = '';
		var qrText = order.qr_code || order.pay_url || '';
		if (qrText && typeof window.SLRenderQR === 'function') {
			window.SLRenderQR(qrContainer, qrText, 200);
		} else {
			qrContainer.innerHTML = '<div style="width:200px;height:200px;display:flex;align-items:center;justify-content:center;font-size:12px;color:#525B68;padding:12px;">请点击下方链接前往收银台</div>';
		}

		if (order.pay_url) {
			modalPayLink.href = order.pay_url;
			modalPayLink.hidden = false;
		} else {
			modalPayLink.hidden = true;
		}

		modal.hidden = false;

		var elapsed = 0;
		state.pollTimer = setInterval(function () {
			elapsed += 2500;
			if (elapsed > 360000) {
				stopPolling();
				modalStatus.textContent = SLConfig.strings.orderExpired;
				return;
			}
			checkOrderStatus(order.out_trade_no, order.display_name, order.amount);
		}, 2500);
	}

	function checkOrderStatus(orderNo, displayName, amount) {
		fetch(SLConfig.restUrl + '/orders/' + encodeURIComponent(orderNo) + '/status', {
			method: 'GET',
			cache: 'no-store'
		})
			.then(function (r) { return r.json(); })
			.then(function (json) {
				if (json && json.paid && state.activeOrderNo === orderNo) {
					stopPolling();
					modalPaying.hidden = true;
					modalSuccess.hidden = false;
					successCopy.textContent = displayName + '，你的 ¥' + amount + ' 支持已加入感谢名单。';
					if (msgInput) msgInput.value = '';
					state.page = 1;
					state.sort = 'newest';
					sortBtns.forEach(function (b) {
						b.classList.toggle('is-active', b.getAttribute('data-sort') === 'newest');
					});
					loadSupporters();
				}
			})
			.catch(function () {});
	}

	if (modalClose) modalClose.addEventListener('click', closeModal);
	if (modalDone) modalDone.addEventListener('click', closeModal);
	if (modal) {
		modal.addEventListener('click', function (e) {
			if (e.target === modal) closeModal();
		});
	}

	function loadSupporters() {
		var url = SLConfig.restUrl + '/supporters?page=' + state.page + '&per_page=' + SLConfig.perPage + '&sort=' + state.sort;
		fetch(url, { cache: 'no-store' })
			.then(function (r) { return r.json(); })
			.then(function (json) {
				if (!json || !json.ok) return;
				if (json.stats) {
					statCount.textContent = json.stats.count;
					statTotal.textContent = SLConfig.currency + json.stats.total_amount;
				}
				var list = json.data || {};
				state.pages = list.pages || 1;
				state.page = list.page || 1;
				var items = list.items || [];
				if (!items.length) {
					ledgerList.innerHTML = '<li class="sl-empty-state">暂时还没有记录，来当第一个吧。</li>';
				} else {
					ledgerList.innerHTML = items.map(function (it) {
						var gwStr = String(it.gateway || '');
						var isWx = gwStr.indexOf('wxpay') !== -1;
						var isOther = gwStr === 'manual_other';
						var displayName = String(it.display_name || '').trim() || '匿名支持者';
						var isAnonRow = (Number(it.user_id || 0) <= 0) || Boolean(it.is_anonymous) || displayName === '匿名' || displayName === '匿名支持者';
						var anonTag = isAnonRow ? '<span class="sl-tag-anon">匿名</span>' : '';
						var initChar = escapeHtml(displayName.slice(0, 1));
						var avatar = isAnonRow
							? ('<div class="sl-avatar is-anon" aria-hidden="true">' + ICON_USER + '</div>')
							: ((it.user_id > 0 && it.avatar_url)
								? ('<div class="sl-avatar" aria-hidden="true"><img class="sl-avatar-img" src="' + escapeHtml(it.avatar_url) + '" alt="" loading="lazy" onerror="this.style.display=\'none\';this.nextElementSibling.style.display=\'flex\';" /><span class="sl-avatar-fallback" style="display:none;">' + initChar + '</span></div>')
								: ('<div class="sl-avatar" aria-hidden="true">' + initChar + '</div>'));
						var msg = it.message ? '<p class="sl-item-msg">' + escapeHtml(it.message) + '</p>' : '';
						return (
							'<li class="sl-ledger-item">' +
								avatar +
								'<div class="sl-item-main">' +
									'<div class="sl-item-meta">' +
										'<span class="sl-donor-name">' + escapeHtml(displayName) + '</span>' +
										anonTag +
										'<span class="sl-item-date">' + escapeHtml(it.paid_date) + '</span>' +
									'</div>' +
									msg +
								'</div>' +
								'<div class="sl-item-right">' +
									'<div class="sl-item-amount">' + SLConfig.currency + escapeHtml(it.amount) + '</div>' +
									(isOther ? '<span class="sl-item-channel is-other">其他</span>' : ('<span class="sl-item-channel ' + (isWx ? 'is-wx' : 'is-ali') + '">' + (isWx ? '微信' : '支付宝') + '</span>')) +
								'</div>' +
							'</li>'
						);
					}).join('');
				}
				if (pagination) {
					pagination.hidden = state.pages <= 1;
					pageInfo.textContent = state.page + ' / ' + state.pages;
					prevPageBtn.disabled = state.page <= 1;
					nextPageBtn.disabled = state.page >= state.pages;
				}
			})
			.catch(function () {});
	}

	sortBtns.forEach(function (btn) {
		btn.addEventListener('click', function () {
			sortBtns.forEach(function (b) { b.classList.remove('is-active'); });
			btn.classList.add('is-active');
			state.sort = btn.getAttribute('data-sort') || 'newest';
			state.page = 1;
			loadSupporters();
		});
	});

	if (prevPageBtn) {
		prevPageBtn.addEventListener('click', function () {
			if (state.page > 1) { state.page--; loadSupporters(); }
		});
	}
	if (nextPageBtn) {
		nextPageBtn.addEventListener('click', function () {
			if (state.page < state.pages) { state.page++; loadSupporters(); }
		});
	}
})();
