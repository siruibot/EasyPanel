function show_sync()
{
	// 历史实现：弹出 artDialog「正在执行中,请稍后...」，再向 #script 注入
	// `?c=index&a=sync`。该后端动作已是空实现，管理端甚至没有 sync 动作，
	// 注入的脚本不会关闭弹窗，于是每次保存 / 开关后都会残留一个模态框，
	// 用户必须手动点关闭。现在各操作成功后都会自行 reload，这里保持空实现，
	// 以兼容大量既有的 `complete: show_sync()` 调用点。
	return;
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