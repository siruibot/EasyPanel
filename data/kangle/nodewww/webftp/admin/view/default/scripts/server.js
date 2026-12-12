var appendcount=0;
function piao_server_add()
{
	//$("#msg").html("");
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	dlog.content('');
	var msg = "<form name='server' action='javascript:server_add();' method='post' class='ep-form'>";
	msg += "<div class='form-group'><label>服务器名称</label><div class='controls'><input id='server' name='server'></div></div>";
	//msg += "<div class='form-group'><label>服务器IP</label><div class='controls'><input id='ip' name='ip'></div></div>";
	msg += "<div class='form-group'><label>NS</label><div class='controls'><input id='ns' name='ns'></div></div>";
	msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><input type='submit' class='btn btn-primary' value='提交'></div>";
	msg += "</form>";
	
	$(".epdlg-content").append(msg);
	//document.getElementById("msg").style.display = 'block';
}
function server_add()
{
	var s = $("#server").val();
	var n = $("#ns").val();
	if (n == '') {
		return alert('名称，NS不能为空');
	}
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type:'post',
		url:'?c=servers&a=serverAdd',
		data:'server=' + s + '&ns=' + n ,
		success:function(msg) {
			if (msg != '成功') {
				dlog.content(msg);
				return ;
			}
			dlog.content("添加成功,请解析"+ n.substr(0,n.length-1)+ "记录");
		}
	});
	setTimeout(function(){
		window.location = window.location;
	},2000);
}
function piao_server_update(server,ns)
{
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type:'get',
		url : '?c=slave&a=slaveGet',
		data: 'server=' + server,
		dataType:'json',
		success:function(msg){
			var count = msg['count'];
		 	var msg = "<form name='server' action='javascript:server_update(\"" + server + "\",\"" + ns + "\" );' method='post' class='ep-form'>";
		 	if (count <= 0) {
				msg += "<div class='form-group'><label>服务器名称</label><div class='controls'><input id='server' name='server' value='" + server + "'></div></div>";
		 	}
			msg += "<div class='form-group'><label>NS</label><div class='controls'><input id='ns' name='ns' value='" + ns + "'></div></div>";
			msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><input type='submit' class='btn btn-primary' value='提交'></div>";
			msg += "</form>";
			$(".epdlg-content").append(msg);
			//document.getElementById("msg").style.display = 'block';
		}	
	});
}
function server_update(oldserver,oldns)
{
	var newserver;
	if (document.getElementById("server") != null && document.getElementById("server") != undefined) {
		newserver = $("#server").val();
	}
	var ns = $("#ns").val();
	if (oldns == ns) {
		close_piao('msg');
		return ;
	}
	var data = 'ns=' + ns + '&oldserver=' + oldserver;
	if (newserver != 'undefined' && newserver !=null) {
		if (newserver != oldserver) {
			data +=  '&newserver=' + newserver;
		}	
	}
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
			type: 'post',
			url : '?c=servers&a=serverUpdate',
			data: data,
			success:function(msg){
				if (msg != "成功") {
					return dlog.content(msg);
				}
				window.location.reload();
		}
	});
}

function close_piao(id)
{
	var el = document.getElementById(id);
	if (el) {
		el.style.display = 'none';
	}
}

function server_del(s)
{
	if (confirm("这将导致删除该服务器下的所有辅助服务器，确定要删除吗?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type:'post',
		url: '?c=servers&a=serverDel',
		data:'server=' + s,
		success:function(msg) {
			if (msg != "成功") {
				dlog.content(msg);
				return ;
			}
			window.location.reload();
		}
	});
}
var step = 1;
var s = new Array(7);
	s.push('1');
	s.push('2');
	s.push('3');
	s.push('4');
	s.push('5');
	s.push('6');
	s.push('7');
var busy = "<span class='ep-loader ep-loader-sm'></span>";

function server_init()
{
	if (confirm("确定要初始化吗") === false){
		return ;
	}
	$.ajax({
		type: 'get',
		url : '?c=bind&a=getInit',
		data: null,
		dataType:'json',
		success:function(msg) {
			if (msg['init'] == 1) {
				var c = confirm("检测系统已经初始化，再次初始化有可能导致不可预料的错误，是否需要重新初始化？");
				if (c === false) {
					return;
				}
			}
			var dlog = art.dialog({id:'id22',content:'正在执行请等待...<br>', icon: 'face-smile',left:'50%',top:'20%'});
			var i = 1;
			function next() {
				if (i > 7) {
					return;
				}
				show_msg(i);
				var current = i++;
				$.ajax({
					type: 'post',
					url : '?c=bind&a=init',
					data: {step: current}
				}).done(function(out) {
					$(".epdlg-content").append($('<span>').text(out)).append('<br>');
					if (out != "成功") {
						return;
					}
					next();
				}).fail(function() {
					$(".epdlg-content").append('<span style="color:var(--color-danger)">请求失败</span><br>');
				});
			}
			next();
		}
	});
}
function show_msg(setp)
{
	switch (setp) {
		case 1:
			$(".epdlg-content").append("正在生成线路安全码...");
			break;
		case 2:
			$(".epdlg-content").append("正在创建所需目录...");
			break;
		case 3:
			$(".epdlg-content").append("正在生成bind配置文件...");
			break;
		case 4:
			$(".epdlg-content").append("正在生成域名解析文件...");
			break;
		case 5:
			$(".epdlg-content").append("正在重启域名服务...");
			break;
		case 6:
			$(".epdlg-content").append("正在同步配置...");
			break;
		case 7:
			$(".epdlg-content").append("正在生成域名配置文件...");
			break;
		default :
			break;
	}
}
/**
 * @user server_init
 */
function slave_del(s,sl)
{
	if (confirm("确定要删除?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type:'post',
		url: '?c=slave&a=slaveDel',
		data:'server=' + s + '&slave=' + sl,
		success:function(msg) {
			if (msg != "成功") {
				dlog.content(msg);
				return;
			}
			window.location.reload();
		}
	});
}
function piao_slave_add(server)
{
	//$("#msg").html("");
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	var msg = "<form name='slave' action='javascript:slave_add();' method='post' class='ep-form'>";
		msg += "<div class='form-group'><label>服务器名称</label><div class='controls'><input id='server' name='server' value='" + server + "'></div></div>";
		msg += "<div class='form-group'><label>服务器IP</label><div class='controls'><input name='slave' id='slave'></div></div>";
		msg += "<div class='form-group'><label>NS</label><div class='controls'><input id='ns' name='ns'></div></div>";
		msg += "<div class='form-group'><label>安全码</label><div class='controls'><input id='skey' name='skey'></div></div>";
		msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><input type='submit' class='btn btn-primary' value='提交'></div>";
		msg += "</form>";
	$(".epdlg-content").append(msg);
	//document.getElementById("server").readOnly = true;
	//document.getElementById("msg").style.display = 'block';
}
var slaveupdate = 0;
function piao_slave_update(server,slave,ns,skey)
{
	//$("#msg").html("");
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	var msg = "<form name='slave' action='javascript:slave_update(\"" + server + "\",\"" + slave + "\");' method='post' class='ep-form'>";
		msg += "<div class='form-group'><label>服务器IP</label><div class='controls'><input name='slave' id='slave' value='" + slave + "'></div></div>";
		msg += "<div class='form-group'><label>NS</label><div class='controls'><input id='ns' name='ns' value='" + ns + "'></div></div>";
		msg += "<div class='form-group'><label>安全码</label><div class='controls'><input id='skey' name='skey' value='" + skey + "'></div></div>";
		msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><input type='submit' class='btn btn-primary' value='提交'></div>";
		msg += "</form>";
	$(".epdlg-content").append(msg);
	//document.getElementById("server").readOnly = true;
	//document.getElementById("msg").style.display = 'block';
}

function slave_update(server,oldslave)
{
	var newslave = $("#slave").val();
	var ns = $("#ns").val();
	var skey = $("#skey").val();
	if (server == "" || oldslave == ""){
		return alert('程序错误');
	}
	if (newslave == "" || ns == "" || skey == "") {
		return alert("输入各项参数不能为空");
	}
	var data = 'server=' + server +'&slave=' + newslave + '&ns=' + ns + '&skey=' + skey + '&oldslave=' +oldslave;
	var url = '?c=slave&a=slaveUpdate';
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type: 'post',
		url : url,
		data: data,
		success:function(msg) {
			if (msg != '成功') {
				dlog.content(msg);
				return;
				//return alert(msg);
			}
			window.location.reload();
		}
	});
}
function slave_add()
{
	var	s= $("#server").val();
	var sk = $("#skey").val();
	var i = $("#slave").val();
	var n = $("#ns").val();
	if (s == "" || sk == "" || i == "" || n == "") {
		return alert("各项参数不能为空");
	}
	var url = '?c=slave&a=slaveAdd';
	var data = 'server=' + s +'&slave=' + i + '&ns=' + n + '&skey=' + sk;
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type: 'post',
		url : url,
		data: data,
		success:function(msg) {
			if (msg != '成功') {
				dlog.content(msg);
				return;
			}
			//alert("添加成功,请解析" + n.substr(0,n.length-1) + "记录");
		}
	});
	setTimeout(function(){
		window.location = window.location;
	},2000);
}