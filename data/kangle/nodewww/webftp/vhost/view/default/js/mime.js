function mime_add()
{
	var file_ext = $("#file_ext").val();
	if (file_ext == "") {
		return alert("文件扩展名不能为空");
	}
	var mime_type = $("#mime_type").val();
	if (mime_type == "") {
		return alert("mime类型不能为空");
	}
	var cache_time = $("#cache_time").val();
	var gzip = 0;
	if ($("#gzip").attr('checked') == 'checked') {
		gzip = 1;
	}
	$.ajax({
		   type: "POST",
		   url: "?c=mime&a=mimeAdd",
		   data: "file_ext=" + file_ext + "&mime_type=" + mime_type + "&cache_time=" + cache_time + "&gzip=" + gzip,
		   success: function(msg){
		    	if (msg != "成功") {
					return alert(msg);
		    	}
		     	window.location.reload();
		   }
	});	
}
function close_msg()
{
	document.getElementById('msg').style.display='none';
}
function del_mime(val)
{
	if (confirm("确认删除?")!=true) {
		return;
	}
	$.ajax({
		type:'POST',
		url:'?c=mime&a=mimeDel',
		data:'file_ext=' + val,
		success:function (msg) {
			if (msg != "成功") {
				return alert(msg);
			}
			window.location.reload();
		}
	});
}