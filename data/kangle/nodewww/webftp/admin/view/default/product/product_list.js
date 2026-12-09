function go_product_form(product)
{
	if(product.substr(0,1)=='_'){
		return;
	}
	{{$target}}.window.location='?c=product&a=sellForm&product='+encodeURIComponent(product);
}
(function () {
	var sel = document.createElement('select');
	sel.name = 'product';
	sel.onchange = function () { go_product_form(this.value); };
	function add(value, label, pad) {
		var opt = document.createElement('option');
		opt.value = value;
		opt.textContent = (pad ? '\u00a0\u00a0' : '') + label;
		sel.appendChild(opt);
	}
	add('_', '--产品快速导航--', false);
	{{foreach from=$products item=product}}
	add('{{$product.type|escape:'javascript'}}_{{$product.id|escape:'javascript'}}', '{{$product.name|escape:'javascript'}}', {{if $product.type!=''}}true{{else}}false{{/if}});
	{{/foreach}}
	var ref = document.currentScript;
	if (ref && ref.parentNode) {
		ref.parentNode.insertBefore(sel, ref.nextSibling);
	} else {
		document.body.appendChild(sel);
	}
})();
