function speed_checkon(val)
{
	var data = 'status=' + val;
	functoin_checkon('?c=speed&a=speedCheckOn',data);
}
function speed_add()
{
	var mode = $("#mode").val();
	var limit = $("#limit").val().trim();
	if (limit == "" || isNaN(limit) || parseInt(limit, 10) <= 0) {
		return alert("带宽值必须是大于 0 的数字");
	}
	var path = $("#path").val().trim();
	if (mode == 'gspeed_limit' && path == "") {
		return alert("该模式目录不能为空!");
	}
	// 以对象形式提交，由 jQuery 负责 URL 编码；此前手工拼接字符串会让
	// 含 & # + 等字符的目录被截断，把限速规则挂到错误路径上。
	$.ajax({
		   type: "POST",
		   url: '?c=speed&a=speedAdd',
		   data: { mode: mode, limit: limit, path: path },
		   success: function(msg){
			   if (msg != "成功"){
			     alert(msg);
			   }
		   		window.location.reload();
		   },
		  complete: function(msg){
			show_sync();
		}
	});
}
function ep_speed_notice(mode)
{
	// 说明只在首次切换模式时展示，localStorage 记住后不再打扰。
	// 隐私模式下读写可能抛异常：失败时按「每次都提示」处理，不影响功能。
	var noticed = false;
	try {
		noticed = localStorage.getItem('np_speed_notice') === '1';
		localStorage.setItem('np_speed_notice', '1');
	} catch (e) {}
	var text;
	switch (mode) {
		case 'speed_limit':
			text = "该模式可以将某个目录的<b>每次请求</b>进行带宽限制<br>";
			break;
		case 'ip_speed_limit':
			text = "该模式可以将<b>每个IP</b>的连接带宽进行限制<br>";
			break;
		case 'gspeed_limit':
			// 分组限制必须指定目录，清空避免沿用上一次的输入
			$("#path").val('');
			text = "该模式可以将某个目录的<b>所有请求</b>分为一组，对这一组的总连接带宽进行限制<br>";
			break;
		default:
			text = "错误哦!!!!!!";
			break;
	}
	if (noticed) {
		return;
	}
	art.dialog({id:'id22', title:'模式说明', content:text, icon: 'face-smile', left:'50%', top:'20%'});
}
function speed_del(id)
{
	if (confirm("确认要删除?") !== true) {
		return;
	}
	$.ajax({
		type:'POST',
		url: '?c=speed&a=speedDel',
		data:'id=' + id,
		success:function(msg) {
			if (msg != "成功") {
				 return alert(msg);
			}
			window.location.reload();
		},
		complete: function(msg){
			show_sync();
		}
	});
}
