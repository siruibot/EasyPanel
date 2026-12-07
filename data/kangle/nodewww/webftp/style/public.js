function show_sync()
{
	// 历史实现：弹出 artDialog「正在执行中,请稍后...」，再向 #script 注入
	// `?c=index&a=sync`。该后端动作已是空实现，管理端甚至没有 sync 动作，
	// 注入的脚本不会关闭弹窗，于是每次保存 / 开关后都会残留一个模态框，
	// 用户必须手动点关闭。现在各操作成功后都会自行 reload，这里保持空实现，
	// 以兼容大量既有的 `complete: show_sync()` 调用点。
	return;
}

/* 以 POST 提交到指定 URL：把「删除 / 重置 / 开关」这类 GET 写操作改为 POST，
   显式携带 CSRF token。注意：form.submit() 不会触发 submit 事件，csrf.js 的
   捕获注入对它无效，必须在这里自己补 _csrf，否则 enforce 档会 403。
   data 为可选的对象字段，用于口令确认等附加参数（如 reauth_pass）。 */
function epPost(url, data)
{
	var f = document.createElement('form');
	f.method = 'POST';
	f.action = url;
	f.style.display = 'none';

	if (data && typeof data === 'object') {
		for (var k in data) {
			if (!Object.prototype.hasOwnProperty.call(data, k)) {
				continue;
			}

			var extra = document.createElement('input');
			extra.type = 'hidden';
			extra.name = k;
			extra.value = data[k] === undefined || data[k] === null ? '' : String(data[k]);
			f.appendChild(extra);
		}
	}

	var token = '';

	if (window.EP_CSRF_TOKEN) {
		token = String(window.EP_CSRF_TOKEN);
	} else if (typeof window.epCsrfToken === 'function') {
		token = window.epCsrfToken();
	} else {
		var meta = document.querySelector('meta[name="csrf-token"]');

		if (meta && meta.getAttribute('content')) {
			token = meta.getAttribute('content');
		}
	}

	if (token) {
		var input = document.createElement('input');
		input.type = 'hidden';
		input.name = window.EP_CSRF_FIELD_NAME || '_csrf';
		input.value = token;
		f.appendChild(input);
	}

	document.body.appendChild(f);
	f.submit();
}

function functoin_checkon(url,data)
{
	if (confirm("确认要执行操作?") !== true) {
		return;
	}
	$.ajax({
		type:'post',
		url: url,
		data: data,
		success:function(msg) {
			if (msg != "成功") {
				alert(msg);
			}
			window.location.reload();
		},
		complete: function(msg){
			show_sync();				
		}
	});
}
function ajax_getdata(url,data)
{
	$.ajax({
		type:'post',
		url: url,
		data: data,
		success:function(msg) {
			return msg;
		}
	});
	
}
function close_piao(id)
{
	document.getElementById(id).style.display = 'none';
	document.getElementById(id).innerHTML = '';
}