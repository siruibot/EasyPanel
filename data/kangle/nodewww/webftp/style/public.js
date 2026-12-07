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
   携带 CSRF token（csrf.js 的 submit 捕获会注入 _csrf）。仅点击时调用，body 已存在。 */
function epPost(url)
{
	var f = document.createElement('form');
	f.method = 'POST';
	f.action = url;
	f.style.display = 'none';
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