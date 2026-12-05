(function(){"use strict";
var d=document,w=window;
function q(s,r){return (r||d).querySelector(s)}
function qa(s,r){return [].slice.call((r||d).querySelectorAll(s))}
function on(e,t,f){if(e)e.addEventListener(t,f,false)}
function cp(t){if(navigator.clipboard&&w.isSecureContext)return navigator.clipboard.writeText(t).then(function(){return true},function(){return false});return Promise.resolve(false)}
function fb(s){var r,sel;try{r=d.createRange();r.selectNodeContents(s);sel=w.getSelection();sel.removeAllRanges();sel.addRange(r);return d.execCommand("copy")}catch(e){return false}finally{if(sel)sel.removeAllRanges()}}
function mark(b){var l=b.getAttribute("data-label")||b.textContent;b.setAttribute("data-label",l);b.textContent="已复制!";b.classList.add("copied");if(b._t)w.clearTimeout(b._t);b._t=w.setTimeout(function(){b.textContent=l;b.classList.remove("copied")},1800)}
function copyInit(){on(d,"click",function(e){var b=e.target&&e.target.closest?e.target.closest(".copy-btn"):null;if(!b)return;var s=d.getElementById(b.getAttribute("data-copy"));if(!s)return;cp(s.textContent).then(function(ok){if(ok||fb(s))mark(b)})})}
function tabs(){var bs=qa(".tab-btn"),ps=qa(".tab-panel");if(!bs.length)return;bs.forEach(function(b){on(b,"click",function(){var t=b.getAttribute("data-tab");bs.forEach(function(x){var a=x===b;x.classList.toggle("active",a);x.setAttribute("aria-selected",a?"true":"false")});ps.forEach(function(p){p.classList.toggle("active",p.getAttribute("data-panel")===t)})})})}
function nav(){var t=q("#navToggle"),l=q("#navLinks");if(!t||!l)return;function set(o){l.classList.toggle("open",o);t.setAttribute("aria-expanded",o?"true":"false");t.setAttribute("aria-label",o?"关闭菜单":"打开菜单")}on(t,"click",function(){set(!l.classList.contains("open"))});l.addEventListener("click",function(e){if(e.target&&e.target.tagName==="A")set(false)});on(d,"click",function(e){if(!l.classList.contains("open"))return;if(t.contains(e.target)||l.contains(e.target))return;set(false)});on(d,"keydown",function(e){if(e.key==="Escape")set(false)});on(w,"resize",function(){if(w.innerWidth>720)set(false)})}
function boot(){copyInit();tabs();nav()}
if(d.readyState==="loading")d.addEventListener("DOMContentLoaded",boot);else boot()
})();
