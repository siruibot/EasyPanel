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
var domain_import_dlg = null;
function ep_domain_import()
{
	var html = '<div class="ep-form">';
		html += '<div class="form-group"><label>覆盖</label><div class="controls"><input id="replace" name="replace" type="checkbox" value="1" checked> 覆盖同名记录</div></div>';
		html += '<div class="form-group"><label>批量内容</label><div class="controls"><textarea id="domain_import_value" rows="10" cols="60" placeholder="www.cdn.com 192.168.1.2"></textarea><span class="form-hint">一行一个，域名和 IP(或目录) 用空格分割</span></div></div>';
		html += '<div class="ep-flex ep-gap-2 ep-mt-4"><input type="button" class="btn btn-primary" value="导入" data-ep-call="domain_import"></div>';
		html += '</div>';
	domain_import_dlg = art.dialog({id:'domain_import', title:'批量添加域名绑定', content: html, icon: 'face-smile'});
}
function domain_import()
{
	var values = $("#domain_import_value").val();
	var replace = $("#replace").prop('checked');
	if (!values) {
		return false;
	}
	domain_import_dlg.close();
	var addmsg = '';
	var last = null;
	var rows = values.split("\n");
	var idx = 0;
	function lineText(domain, msg, ok) {
		addmsg += '<div class="' + (ok ? 'text-success' : 'text-danger') + '">' + $('<div>').text(domain + msg).html() + '</div>';
	}
	function done() {
		if (!addmsg) {
			return;
		}
		addmsg += '<div class="ep-flex ep-gap-2 ep-mt-4"><input type="button" class="btn btn-primary" value="关闭" data-ep-call="ep_reload"></div>';
		art.dialog({id:'domain_import_msg', title:'批量导入', content: addmsg, icon: 'face-smile', esc:false});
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
				$("#domain").prop("disabled", true);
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
	$("#domain").prop("disabled", false);
	if($("#proto").length>0){
		$("#subdir").val("");
		$("#proto").val('http');
	}
	$("#button_import").show();
	$("#button_cancel").hide();
	replace = 0;
}
/* 回源协议提示：选 https 或协议跟随时，源站必须先配好 SSL 证书。
   由 data-ep-change="proto_notice" 调用，选中值作为参数传入。 */
function proto_notice(proto)
{
	if (proto === 'https' || proto === 'follow') {
		alert('选择此项必须先在源站配置好SSL证书');
	}
}
