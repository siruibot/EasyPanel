var xmlhttp=false;
function xxkf_obj(id) 
{ 
		if (document.getElementById) 
			return document.getElementById(id); 
		else if (document.all)
			return document.all(id);
		return document.layers[id];
}
function $(id)
{
	return xxkf_obj(id);
}
function create_xmlhttp(){
	var obj=false;
	/*@cc_on @*/
	/*@if (@_jscript_version >= 5)
	// JScript gives us Conditional compilation, we can cope with old IE versions.
	// and security blocked creation of the objects.
	 try {
	  obj = new ActiveXObject("Msxml2.XMLHTTP");
	 } catch (e) {
	  try {
	   obj = new ActiveXObject("Microsoft.XMLHTTP");
	  } catch (E) {
	   obj = false;
	  }
	 }
	@end @*/
	if (!obj && typeof XMLHttpRequest!='undefined') {
			try {
					obj = new XMLHttpRequest();
			} catch (e) {
					obj=false;
			}
	}
	if (!obj && window.createRequest) {
			try {
					obj = window.createRequest();
			} catch (e) {
					obj=false;
			}
	}
	return obj;
}
function ajax_open_url(url,result_func)
{
	xmlhttp=create_xmlhttp();	
	xmlhttp.open("GET",url,true);
	xmlhttp.onreadystatechange=result_func;
	xmlhttp.send(null);
}
function ajax_open_url2(url,result_func)
{
	xmlhttp2=create_xmlhttp();	
	xmlhttp2.open("GET",url,true);
	xmlhttp2.onreadystatechange=function (){
		result_func(xmlhttp2);
	};
	xmlhttp2.send(null);
}
/**
 * 把对象序列化成 application/x-www-form-urlencoded。
 * 数组按 PHP 约定展开为 name[]，供批量文件操作使用。
 */
function ep_serialize_fields(fields)
{
	var parts = [];
	if (!fields) {
		return '';
	}
	for (var k in fields) {
		if (!Object.prototype.hasOwnProperty.call(fields, k)) {
			continue;
		}
		var v = fields[k];
		if (Object.prototype.toString.call(v) === '[object Array]') {
			for (var i = 0; i < v.length; i++) {
				parts.push(encodeURIComponent(k + '[]') + '=' + encodeURIComponent(v[i] == null ? '' : v[i]));
			}
		} else {
			parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(v == null ? '' : v));
		}
	}
	return parts.join('&');
}
/**
 * 以 POST 提交一个临时表单。
 * 写操作必须 POST：仅靠 GET 链接触发会被 CSRF 守卫（只校验 POST）放过。
 * _csrf 取当前页面 meta，和 csrf.js 同一来源。
 */
function ep_post_go(url, fields)
{
	var f = document.createElement('form');
	f.method = 'post';
	f.action = url;
	f.style.display = 'none';
	if (fields) {
		for (var k in fields) {
			if (!Object.prototype.hasOwnProperty.call(fields, k)) {
				continue;
			}
			var v = fields[k];
			if (Object.prototype.toString.call(v) === '[object Array]') {
				for (var i = 0; i < v.length; i++) {
					var ai = document.createElement('input');
					ai.type = 'hidden';
					ai.name = k + '[]';
					ai.value = (v[i] == null ? '' : v[i]);
					f.appendChild(ai);
				}
			} else {
				var el = document.createElement('input');
				el.type = 'hidden';
				el.name = k;
				el.value = (v == null ? '' : v);
				f.appendChild(el);
			}
		}
	}
	var token = (typeof window.epCsrfToken === 'function') ? window.epCsrfToken() : '';
	if (token) {
		var t = document.createElement('input');
		t.type = 'hidden';
		t.name = '_csrf';
		t.value = token;
		f.appendChild(t);
	}
	document.body.appendChild(f);
	f.submit();
}
/**
 * 以原生 XHR 发 POST；回调约定与 ajax_open_url 一致（读取全局 xmlhttp）。
 * 原生 XHR 不在 csrf.js 的 $.ajaxPrefilter 覆盖范围内，需手动带 token 头/字段。
 */
function ep_ajax_post(url, fields, result_func)
{
	var body = ep_serialize_fields(fields);
	var token = (typeof window.epCsrfToken === 'function') ? window.epCsrfToken() : '';
	if (token) {
		body += (body ? '&' : '') + '_csrf=' + encodeURIComponent(token);
	}
	xmlhttp = create_xmlhttp();
	xmlhttp.open('POST', url, true);
	xmlhttp.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
	if (token) {
		xmlhttp.setRequestHeader('X-CSRF-Token', token);
	}
	xmlhttp.onreadystatechange = result_func;
	xmlhttp.send(body);
}
function show_div(div_name,flag)
{
	var el=xxkf_obj(div_name);
	if(flag)
		el.style.display='';
	else
		el.style.display='none';
}