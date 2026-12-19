/* TDC shared script — TDC-Office-Plan/brand/tdc-shared.js
   ONE copy lives in every TDC app next to index.html and must match this file exactly (the design check compares them).
   Load it with <script src="tdc-shared.js" defer></script>. It needs nothing from the app.
   What it does: group headings (class "tdc-gh") get the fold arrow, a real button (the heading stays a heading for
   screen readers, #324); tapping the heading or the arrow folds or opens its group,
   and folded groups are remembered on this device. Works after every re-render (it watches the page).
   A heading with data-nofold (e.g. Settings list page on phones) is only a heading: no arrow, no folding.
   A heading with data-fold-phone starts folded on phones (640px and narrower) until it is opened there;
   that choice is remembered like any other fold (e.g. the Daysheet's "At a glance" cards).
   Back closes a panel (Ryan, 2026-12-16): while a dialog or sheet (class "tdc-scrim") is open, the phone's or
   browser's Back closes it, the same as Esc or its Close button, instead of leaving the page. Unsaved changes
   still ask first, because it goes through the app's own Esc / Close. */
(function(){
  "use strict";
  var KEY="tdc-folds:"+location.pathname;
  var folds={};
  try{folds=JSON.parse(localStorage.getItem(KEY)||"{}")||{}}catch(e){folds={}}
  var CHEV='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
  function label(h){
    if(h.dataset.gk)return h.dataset.gk;
    var f=h.firstElementChild||h;
    return (f.textContent||"").replace(/\s+/g," ").trim().slice(0,80);
  }
  function rowsOf(h){
    var out=[],n=h.nextElementSibling;
    while(n&&!n.classList.contains("tdc-gh")){out.push(n);n=n.nextElementSibling}
    return out;
  }
  function phoneDefault(h){
    return h.hasAttribute("data-fold-phone")&&!!window.matchMedia&&matchMedia("(max-width:640px)").matches;
  }
  function isShut(h,k){
    return Object.prototype.hasOwnProperty.call(folds,k)?!!folds[k]:phoneDefault(h);
  }
  function apply(h){
    var k=label(h),shut=isShut(h,k),c=h.querySelector(".tdc-gchev");
    h.setAttribute("data-open",shut?"false":"true");
    if(c)c.setAttribute("aria-expanded",shut?"false":"true");
    rowsOf(h).forEach(function(r){r.classList.toggle("tdc-gfold",shut)});
  }
  function prep(h){
    if(h.dataset.tdcGh)return;
    h.dataset.tdcGh="1";
    /* The heading stays a heading (#324): the fold arrow is the button. Clicking anywhere on the heading still folds. */
    if(h.getAttribute("role")==="button"){h.removeAttribute("role");if(h.getAttribute("tabindex")==="0")h.removeAttribute("tabindex")}
    h.removeAttribute("aria-expanded");
    var c=h.querySelector(".tdc-gchev");
    if(!c){
      c=document.createElement("button");c.type="button";c.className="tdc-gchev";c.innerHTML=CHEV;
      var cnt=h.querySelector(".tdc-gcount"),first=h.firstElementChild;
      var after=cnt||first;
      if(after&&after.parentNode===h)h.insertBefore(c,after.nextSibling);else h.appendChild(c);
    }else if(c.tagName!=="BUTTON"){c.setAttribute("role","button");c.setAttribute("tabindex","0")}
    c.setAttribute("aria-label",label(h)||"Group");
    apply(h);
  }
  function scan(root){
    (root||document).querySelectorAll(".tdc-gh:not([data-nofold])").forEach(function(h){h.dataset.tdcGh?apply(h):prep(h)});
  }
  function toggle(h){
    var k=label(h),shut=isShut(h,k);
    if(shut){if(phoneDefault(h))folds[k]=0;else delete folds[k]}else folds[k]=1;
    try{localStorage.setItem(KEY,JSON.stringify(folds))}catch(e){}
    apply(h);
  }
  document.addEventListener("click",function(e){
    var h=e.target.closest&&e.target.closest(".tdc-gh");
    if(!h)return;
    if(e.target.closest("a,button:not(.tdc-gchev),input,label,select,textarea,summary,[data-nofold]"))return;
    toggle(h);
  });
  document.addEventListener("keydown",function(e){
    var t=e.target;
    if((e.key==="Enter"||e.key===" ")&&t.classList&&t.classList.contains("tdc-gchev")&&t.tagName!=="BUTTON"){var h=t.closest(".tdc-gh");if(h&&!h.hasAttribute("data-nofold")){e.preventDefault();toggle(h)}}
  });
  var pending=false;
  function later(){if(pending)return;pending=true;requestAnimationFrame(function(){pending=false;scan()})}
  function start(){scan();new MutationObserver(later).observe(document.body,{childList:true,subtree:true})}
  if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",start);else start();
})();
(function(){
  "use strict";
  /* Back closes the open panel: one history entry while any .tdc-scrim is showing. */
  if(!window.history||!history.pushState)return;
  var marked=false,ours=false,busy=false;
  function shown(){
    var all=document.querySelectorAll(".tdc-scrim"),top=null;
    for(var i=0;i<all.length;i++){if(!all[i].hidden&&all[i].getClientRects().length)top=all[i]}
    return top;
  }
  function mark(){try{history.pushState({tdcPanel:1},"",location.href);marked=true}catch(e){}}
  function check(){
    if(busy)return;
    var open=!!shown();
    if(open&&!marked)mark();
    else if(!open&&marked){marked=false;if(history.state&&history.state.tdcPanel){ours=true;history.back()}}
  }
  addEventListener("popstate",function(){
    if(ours){ours=false;return}
    if(!marked)return;
    marked=false;
    var top=shown();if(!top)return;
    busy=true;
    document.dispatchEvent(new KeyboardEvent("keydown",{key:"Escape",bubbles:true,cancelable:true}));
    setTimeout(function(){
      var still=shown();
      if(still&&still===top){var c=still.querySelector("[data-close],.tdc-dialog-close,button[aria-label=\"Close\"]");if(c)c.click()}
      setTimeout(function(){busy=false;if(shown())mark()},60);
    },60);
  });
  var pending=false;
  function later(){if(pending)return;pending=true;requestAnimationFrame(function(){pending=false;check()})}
  function start(){check();new MutationObserver(later).observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:["hidden","class","open"]})}
  if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",start);else start();
})();
