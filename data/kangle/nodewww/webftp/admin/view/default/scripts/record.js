function record_del(id,domain,name)
{
	if (confirm("确定要删除?") === false) {
		return;
	}
	if (domain == "") {
		return alert("参数错误");
	}	
	$.ajax({
		type:'post',
		url: '?c=record&a=recordDel',
		data:{id: id, domain: domain, name: name},
		success:function(msg) {
			if (msg != "成功") {
				return alert(msg);
			}
			window.location.reload();
		}
	});
}
function domain_dig(domain,name)
{
	$.ajax({
		type:'get',
		url:'?c=record&a=domainDig',
		data:{domain: domain, name: name},
		dataType:'json',
		success:function(msg){
			if (msg['code'] == 404) {
				return alert('程序错误');
			}
			var dlog = art.dialog({id:'record_dig', title:'解析查询', icon: 'face-smile', left:'50%', top:'20%'});
			if (msg['code'] != 200) {
				dlog.icon('error');
				dlog.content('查询出错');
				return;
			}
			// 解析结果是外部 DNS 数据：按纯文本写入，避免被当成 HTML 执行
			var pre = document.createElement('pre');
			pre.className = 'epdlg-pre';
			pre.textContent = msg['dig'] == null ? '' : String(msg['dig']);
			dlog.content(pre);
		}
	});
}
