	var sortIndex = 2;
	var sortDesc = false;
	var rqs=[];
		
	function ep_id(id)
	{
		return document.getElementById(id);
	}
	/* 连接列表来自 kangle，请求 URI / referer 由任意访客控制；
	   直接拼进 innerHTML 会让 "?x=<img onerror=...>" 在面板内执行。 */
	function epEsc(v)
	{
		return String(v == null ? '' : v)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}
	function showRequest()
	{
		var s = '<div class="ep-table-responsive"><table class="ep-table"><thead>';
			s += '<tr >';
			s += '	  <th><a href="#" data-ep-call="sortrq" data-ep-arg0="1">源地址</a></th>';
			s += '	  <th><a href="#" data-ep-call="sortrq" data-ep-arg0="2">时间</a></th>';
			s += '	  <th><a href="#" data-ep-call="sortrq" data-ep-arg0="3">状态</a></th>';
			s += '	  <th><a href="#" data-ep-call="sortrq" data-ep-arg0="4">请求</a></th>';
			s += '	  <th><a href="#" data-ep-call="sortrq" data-ep-arg0="5">网址</a></th>';
			s += '	  <th><a href="#" data-ep-call="sortrq" data-ep-arg0="6">目标地址</a></th>';
			s += '	  <th><a href="#" data-ep-call="sortrq" data-ep-arg0="7">referer</a></th>';
			s += '	  <th>HTTP</th>';
			s += '	  <th>Cache</th>';
			s += '</tr></thead>';
		for(var i=0;i<rqs.length;i++){
			s +='<tr>';
			for(var j=1;j<rqs[i].length;j++){
				if (j==1) {
					s += '<td>'+epEsc(rqs[i][j])+'<a href="#" data-ep-call="banip" data-ep-arg0="'+epEsc(rqs[i][j])+'">&nbsp;禁止</a></td>';
				}else{
					s += '<td>'+epEsc(rqs[i][j])+'</td>';
				}
			}
			s += '</tr>';
		}
		s += '</table></div>';
		ep_id('rq').innerHTML = s;
	}
	function banip(ip)
	{
		if(ip.indexOf(":")>0){
			ip = ip.slice(0, ip.indexOf(":"));
		}
		var life_time = prompt("禁止时间:分钟(0为永久)",'0');
		if (life_time == "") {
			life_time = 60;
		}
		jQuery.post('?c=banip&a=addBanip&ajax=1', {ip: ip, life_time: life_time}, function (msg) {
			if (msg != '成功') {
				alert(msg);
			}
			window.location.reload();
		});
	}
	function sortRequest(a,b)
	{
		if (sortIndex==2) {	
			if (sortDesc) {
				return b[sortIndex] - a[sortIndex];
			} else {
				return a[sortIndex] - b[sortIndex];
			}
		}
		if(sortDesc){
			return b[sortIndex].localeCompare(a[sortIndex]);
		}
		return a[sortIndex].localeCompare(b[sortIndex]);
	}
	function sortrq(index)
	{	
		if(sortIndex!=index){
			sortDesc = false;
			sortIndex = index;
		} else {
			sortDesc = !sortDesc;
		}
		rqs.sort(sortRequest);
		showRequest();
	}