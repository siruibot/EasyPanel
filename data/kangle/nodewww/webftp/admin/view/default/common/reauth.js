/**
 * reauth.js —— 宿主级操作的二次密码确认弹层（1-D / SEC-12）
 *
 * 为什么必须存在它：
 *   runtime.php 的 csrf_enforce_level() 把「改 SSH 端口 / 开关 SSH / 改宿主 root
 *   密码 / 停止重启容器」等动作登记为 CSRF_REAUTH_STRICT，守卫会在缺少 reauth_pass
 *   时直接 403。这道闸只在前端真的弹出密码框时才是「防护」，否则就只是
 *   「把功能锁死」——三者缺一，管理员都会以为面板坏了。本文件就是补上那一环。
 *
 * 为什么不用原生 prompt()：
 *   prompt() 无法遮蔽输入，密码会明文显示在屏幕上，与「二次确认」的目的背道而驰。
 *
 * 为什么不用 artDialog：
 *   项目虽已引入 artDialog，但其版本 API 与皮肤在各页面用法不一，且本弹层需要
 *   精确控制「密文输入 + 回车提交 + ESC 取消 + 提交期间锁定」。自绘一个轻量层
 *   更可控，也不引入对第三方弹窗组件的隐性依赖。
 *
 * 用法：
 *   epReauth({ title: '安全确认', message: '此操作不可逆，请输入面板管理员密码。' },
 *            function (password) { $.post(url, { reauth_pass: password }, ...); });
 *   用户取消或关闭则不回调。
 *
 * 依赖：无（不依赖 jQuery，便于在任何页面加载顺序下可用）。
 */
(function (window, document) {
	'use strict';

	/** 当前是否已打开弹层，防止宿主级操作被重复触发时叠出多个弹层 */
	var opened = false;

	/**
	 * 构建弹层 DOM
	 * @param {Object} opts 配置项
	 * @param {Function} onConfirm 确认回调，接收密码字符串
	 * @param {Function} onClose 关闭回调（确认或取消都会调用一次）
	 * @returns {HTMLElement} 遮罩层元素
	 */
	function build(opts, onConfirm, onClose) {
		// 打开前的焦点位置：关闭后归还，键盘用户不会丢失上下文
		var returnFocus = document.activeElement;
		var overlay = document.createElement('div');
		overlay.setAttribute('data-ep-reauth', '1');
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		overlay.setAttribute('aria-labelledby', 'epReauthTitle');
		overlay.style.cssText = 'position:fixed;left:0;top:0;right:0;bottom:0;'
			+ 'background:rgba(15,23,42,.55);display:flex;align-items:center;justify-content:center;'
			+ 'z-index:100000;padding:16px;';

		var card = document.createElement('div');
		card.style.cssText = 'width:420px;max-width:92vw;background:var(--color-bg-elevated,#fff);'
			+ 'color:var(--color-font-primary,#0f172a);border:1px solid var(--color-border,#e2e8f0);'
			+ 'border-radius:12px;box-shadow:0 18px 48px rgba(15,23,42,.24);overflow:hidden;'
			+ 'font-family:var(--font-family-base,-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif);';

		var header = document.createElement('div');
		header.id = 'epReauthTitle';
		header.style.cssText = 'padding:16px 20px 0;font-size:16px;font-weight:600;color:var(--color-font-primary,#0f172a);';
		header.appendChild(document.createTextNode(opts.title || '安全确认'));

		var body = document.createElement('div');
		body.style.cssText = 'padding:10px 20px 16px;font-size:13px;line-height:1.7;color:var(--color-font-secondary,#475569);';
		body.appendChild(document.createTextNode(opts.message || ''));

		var input = document.createElement('input');
		input.type = 'password';
		input.autocomplete = 'off';
		input.placeholder = '请输入面板管理员密码';
		input.style.cssText = 'width:100%;box-sizing:border-box;margin-top:12px;padding:9px 12px;'
			+ 'color:var(--color-font-primary,#0f172a);background:var(--color-bg,#fff);'
			+ 'border:1px solid var(--color-border-hover,#cbd5e1);border-radius:6px;font-size:14px;outline:none;';
		body.appendChild(input);

		var err = document.createElement('div');
		err.style.cssText = 'display:none;margin-top:8px;font-size:12px;color:var(--color-danger,#dc2626);';
		body.appendChild(err);

		var footer = document.createElement('div');
		footer.style.cssText = 'padding:12px 20px 18px;display:flex;justify-content:flex-end;gap:10px;';

		var cancel = document.createElement('button');
		cancel.type = 'button';
		cancel.appendChild(document.createTextNode('取消'));
		cancel.style.cssText = 'padding:8px 16px;border:1px solid var(--color-border,#cbd5e1);'
			+ 'background:var(--color-bg-elevated,#fff);color:var(--color-font-secondary,#334155);'
			+ 'border-radius:6px;font-size:13px;cursor:pointer;';

		var ok = document.createElement('button');
		ok.type = 'button';
		ok.appendChild(document.createTextNode('确认'));
		ok.style.cssText = 'padding:8px 16px;border:none;background:var(--color-danger,#dc2626);color:#fff;'
			+ 'border-radius:6px;font-size:13px;cursor:pointer;';

		footer.appendChild(cancel);
		footer.appendChild(ok);

		card.appendChild(header);
		card.appendChild(body);
		card.appendChild(footer);
		overlay.appendChild(card);

		var confirmed = false;

		function close() {
			if (opened) {
				opened = false;
			}
			document.removeEventListener('keydown', onKey, true);
			if (overlay.parentNode) {
				overlay.parentNode.removeChild(overlay);
			}
			// 解除背景锁定（若同时还有页面弹层，public.js 会重新加回）
			if (typeof window.epSyncModalLock === 'function') {
				window.epSyncModalLock();
			} else {
				document.body.classList.remove('ep-modal-open');
			}
			// 焦点归还到触发二次确认的按钮
			if (returnFocus && typeof returnFocus.focus === 'function' &&
				document.documentElement.contains(returnFocus) && returnFocus.getClientRects().length) {
				try {
					returnFocus.focus({ preventScroll: true });
				} catch (e) {
					returnFocus.focus();
				}
			}
			if (typeof onClose === 'function') {
				onClose(confirmed);
			}
		}

		function submit() {
			var value = input.value;

			if (!value) {
				err.textContent = '请输入密码后再确认。';
				err.style.display = 'block';
				input.focus();
				return;
			}

			ok.disabled = true;
			ok.textContent = '校验中…';
			// 先标记「已确认」再关闭，供 onClose 区分「确认提交」与「取消」
			confirmed = true;
			close();
			onConfirm(value);
		}

		function onKey(event) {
			if (event.key === 'Escape') {
				event.stopPropagation();
				event.preventDefault();
				close();
			} else if (event.key === 'Enter') {
				event.stopPropagation();
				event.preventDefault();
				submit();
			} else if (event.key === 'Tab') {
				// 焦点锁在弹层内，Tab / Shift+Tab 不落到背后的页面
				var list = overlay.querySelectorAll(
					'a[href], button:not([disabled]), input:not([disabled]), ' +
					'select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
				);
				if (!list.length) {
					return;
				}
				var first = list[0];
				var last = list[list.length - 1];
				if (!overlay.contains(document.activeElement)) {
					event.preventDefault();
					first.focus();
				} else if (event.shiftKey && document.activeElement === first) {
					event.preventDefault();
					last.focus();
				} else if (!event.shiftKey && document.activeElement === last) {
					event.preventDefault();
					first.focus();
				}
			}
		}

		cancel.addEventListener('click', close);
		ok.addEventListener('click', submit);
		// 点遮罩空白处关闭；点卡片内部不关闭，避免误触中断输入
		overlay.addEventListener('click', function (event) {
			if (event.target === overlay) {
				close();
			}
		});
		document.addEventListener('keydown', onKey, true);

		return overlay;
	}

	/**
	 * 弹出二次密码确认
	 *
	 * @param {Object}   opts      { title, message }
	 * @param {Function} callback  用户确认并输入密码后调用，接收密码；取消则不调用
	 * @returns {boolean} 弹层是否成功打开（已有一个打开中则返回 false）
	 */
	window.epReauth = function (opts, callback) {
		if (opened || typeof callback !== 'function') {
			return false;
		}

		opened = true;

		var overlay = build(opts || {}, callback, function (confirmed) {
			opened = false;

			// 用户取消/ESC/点遮罩关闭时通知调用方，便于恢复按钮等 UI 状态
			if (!confirmed && opts && typeof opts.onCancel === 'function') {
				opts.onCancel();
			}
		});

		(document.body || document.documentElement).appendChild(overlay);

		// 与页面弹层共用背景锁定；关闭时由 close() 统一解除
		if (typeof window.epSyncModalLock === 'function') {
			window.epSyncModalLock();
		} else {
			document.body.classList.add('ep-modal-open');
		}

		var input = overlay.getElementsByTagName('input')[0];

		if (input) {
			input.focus();
		}

		return true;
	};

	/**
	 * 便捷封装：先弹二次确认，再把密码并入既有请求参数后发起 $.post
	 *
	 * 为什么单独提供：宿主级操作的处理函数高度相似（都是「确认 → 带 reauth_pass
	 * 重发一次」），集中封装可避免每个页面各自拼参数时漏掉 reauth_pass。
	 *
	 * @param {Object}   opts     { title, message }
	 * @param {string}   url      请求地址
	 * @param {Object}   data     业务参数（本函数会追加 reauth_pass，调用方无需关心）
	 * @param {Function} done     $.post 的成功回调
	 * @param {Function} fail     $.post 的失败回调（可选）
	 * @returns {void}
	 */
	window.epReauthPost = function (opts, url, data, done, fail) {
		window.epReauth(opts, function (password) {
			var payload = data || {};
			payload.reauth_pass = password;

			var jq = window.jQuery ? window.jQuery.post(url, payload, done, 'json') : null;

			if (jq && typeof jq.fail === 'function') {
				jq.fail(function (xhr) {
					// 401：会话过期。若不在此统一兜住，各调用点只会看到一个
					// 解析失败的请求，用户得到的提示是「未知错误」，
					// 而真实原因（需要重新登录）被吞掉。
					if (xhr && xhr.status === 401) {
						var m = '会话已过期，请重新登录后再试。';

						try {
							var j = JSON.parse(xhr.responseText);
							if (j && j.msg) {
								m = j.msg;
							}
						} catch (e) {}

						alert(m);
						window.top.location.href = '?c=session&a=loginForm';

						return;
					}

					if (typeof fail === 'function') {
						fail.apply(this, arguments);
					} else if (xhr && xhr.status === 403) {
						alert('二次确认失败或无权执行该操作。');
					}
				});
			}
		});
	};

	/**
	 * 给原生 <form> 接管二次确认
	 *
	 * 用法：<form method="post" data-ep-reauth="确认文案" data-ep-reauth-title="标题">
	 *   - 模板不再写 onsubmit=confirm(...)，避免「系统确认框」与「口令弹层」
	 *     同时出现、互相抢焦点；
	 *   - 提交时先阻止默认行为，弹出密码框，确认后写入 reauth_pass 再真正提交；
	 *   - 用户取消则不提交，表单保持原状。
	 *
	 * 为什么在捕获阶段：业务代码可能在冒泡阶段挂 submit 处理器，捕获阶段先
	 * preventDefault 能保证弹层与后续提交的先后顺序稳定。
	 */
	function bindFormReauth() {
		document.addEventListener('submit', function (event) {
			var form = event.target;

			if (!form || form.nodeName !== 'FORM' || !form.hasAttribute('data-ep-reauth')) {
				return;
			}

			// 已通过口令确认的表单放行，避免 requestSubmit 再次触发弹层
			if (form.getAttribute('data-ep-reauth-done') === '1') {
				return;
			}

			event.preventDefault();
			event.stopPropagation();

			var message = form.getAttribute('data-ep-reauth') || '请输入面板管理员密码以确认。';
			var title = form.getAttribute('data-ep-reauth-title') || '安全确认';

			window.epReauth({ title: title, message: message }, function (password) {
				var input = form.querySelector('input[name="reauth_pass"]');

				if (!input) {
					input = document.createElement('input');
					input.type = 'hidden';
					input.name = 'reauth_pass';
					form.appendChild(input);
				}

				input.value = password;
				form.setAttribute('data-ep-reauth-done', '1');

				try {
					// requestSubmit 会保留原生校验与其它 submit 处理器；不支持时退回 submit
					if (typeof form.requestSubmit === 'function') {
						form.requestSubmit();
					} else {
						form.submit();
					}
				} finally {
					// 提交是同步发起的，立即清除标记：避免 bfcache 恢复页面后
					// 再次提交时跳过口令确认（服务端虽仍会 403，但体验会变成报错）
					form.removeAttribute('data-ep-reauth-done');
				}
			});
		}, true);
	}

	/**
	 * 跳转型操作（<a href="javascript:..."> 里调用 epPost）的二次确认封装
	 *
	 * 口令通过隐藏表单字段提交，不拼进 URL，避免出现在访问日志 / 浏览器历史。
	 *
	 * @param {Object} opts   { title, message }
	 * @param {string} url    提交地址
	 * @param {Object} data   业务参数（本函数会追加 reauth_pass）
	 * @returns {void}
	 */
	window.epReauthGo = function (opts, url, data) {
		window.epReauth(opts, function (password) {
			if (typeof window.epPost !== 'function') {
				return;
			}

			var payload = data || {};
			payload.reauth_pass = password;

			window.epPost(url, payload);
		});
	};

	bindFormReauth();
}(window, document));
