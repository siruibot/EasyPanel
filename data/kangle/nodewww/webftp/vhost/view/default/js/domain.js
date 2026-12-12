var replace = 0;
function domain_add()
{
	var domain = $("#domain").val();
	var subdir = $("#subdir").val();
	var proto = $("#proto").val();
	if(domain == ''){
		return alert('域名不能为空');
	}
	if($("#proto").length>0 && subdir==''){
		return alert('源站IP不能为空');
	}
	$.ajax({
		type:'POST',
		url: '?c=domain&a=add',
		data: {domain: domain, subdir: subdir, proto: proto, replace: replace},
		success:function(msg){
			if (msg != "成功"){
				return alert(msg);
			}
		},
		complete:function(){
			show_sync();
			window.location = window.location;
		}
	});
}
var dialog = null;
function piao_domain_import()
{
	var html = '<div>覆盖:<input id="replace" name="replace" type=checkbox value=1 checked></div>';
		html += '<div class="piao_div">一行一个，域名和IP(或目录)用空格分割</div>';
		html += '<div class="piao_div"><textarea id="domain_import_value" rows=10 cols=60 placeholder="www.cdn.com 192.168.1.2"></textarea>';
		html += '<div><input type=button class="btn btn-warning" value="导入" onclick="domain_import()"></div>';
		var d = art.dialog({id:'domain_import'});
		d.title('批量添加域名绑定');
		d.content(html);
		dialog = d;
}
function domain_import()
{
	var values = $("#domain_import_value").val();
	var replace = $("#replace").attr('checked');
	if (!values) {
		return false;
	}
	dialog.close();
	var addmsg = '';
	var last = null;
	var rows = values.split("\n");
	var idx = 0;
	function lineText(domain, msg, ok) {
		addmsg += '<div class="' + (ok ? 'green' : 'red') + '">' + $('<div>').text(domain + msg).html() + '</div>';
	}
	function done() {
		if (!addmsg) {
			return;
		}
		var pd = art.dialog({id:'domain_import_msg',title:'批量导入',esc:false});
		pd.content(addmsg);
		$(".epdlg-close").bind("click",function(){
			window.location = window.location;
		});
	}
	function next() {
		if (idx >= rows.length) {
			done();
			return;
		}
		var row = rows[idx++].split(' ');
		var domain = row[0];
		if (!domain) {
			done();
			return;
		}
		var ip = row[1];
		if (!ip) {
			if (last) {
				ip = last;
			} else {
				lineText(domain, '没有值,增加失败', false);
				next();
				return;
			}
		}
		$.ajax({
			url:'?c=domain&a=add',
			type:'POST',
			data:{domain: domain, subdir: ip, replace: replace ? 1 : 0}
		}).done(function(a){
			var ok = (a == '成功');
			if (ok) {
				last = ip;
			}
			lineText(domain, a, ok);
		}).always(next);
	}
	next();
}
function domain_del(val, id)
{
	if (confirm("确定要删除?") != true) {
		return;
	}
	$.ajax({
		type:'POST',
		url: '?c=domain&a=del',
		data: {domain: val},
		success:function(msg){
			if(msg != "成功"){
				return alert(msg);
			}
		},
		complete:function(){
			show_sync();
			window.location.reload();
		}
	});
}
function domain_edit(val)
{
	$.ajax({
		type:'GET',
		url: '?c=domain&a=info&domain=' + encodeURIComponent(val),
		dataType: "json",
		success:function(data){
			if(data.code == 0){
				$("#domain").val(val);
				$("#domain").attr("disabled", true);
				$("#subdir").val(data.subdir);
				$("#proto").val(data.proto);
				$("#button_import").hide();
				$("#button_cancel").show();
				replace = 1;
			}else{
				return alert(data.msg);
			}
		}
	});
}
function cancel_edit(val)
{
	$("#domain").val("");
	$("#domain").attr("disabled", false);
	if($("#proto").length>0){
		$("#subdir").val("");
		$("#proto").val('http');
	}
	$("#button_import").show();
	$("#button_cancel").hide();
	replace = 0;
}
