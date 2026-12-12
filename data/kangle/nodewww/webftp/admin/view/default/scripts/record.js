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
