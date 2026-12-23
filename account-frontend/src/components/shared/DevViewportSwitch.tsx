// Local-development-only "Phone ⇄ Desktop" switch (owner 2026-12-23): lets a phone show the desktop layout
// (viewport width 1440, pinch-zoom works) because iOS Chrome/Safari can't zoom out past the page's viewport.
// Shared code: byte-identical in every product (studio, roleplay, intelligence, account, data-source; sync tests).
//
// On only when NEXT_PUBLIC_DEV_VIEWPORT_SWITCH=1 (set ONLY in infra/local/docker-compose.yml) and not a
// production build. Prod images never set it, so the condition is constant-false there and nothing renders.
// Mount it once inside <head> of the root layout. It renders one inline script (no React state) that:
//   - applies the stored choice before first paint (localStorage per host; ?desktop=1 / ?desktop=0 sets it),
//   - keeps every <meta name="viewport"> in the chosen mode (React may add a second one while hydrating, and on
//     client navigations),
//   - adds a small black/white pill bottom-left (beside Next's dev badge) to toggle; React never owns it, so no
//     hydration issues. In Desktop mode the pill is scaled up so it keeps the same size on the phone screen.

const SCRIPT = `(function(){try{
var K='re-dev-viewport',W='width=1440',d=document,ls=window.localStorage;
var q=new URLSearchParams(location.search).get('desktop');
if(q==='1')ls.setItem(K,'desktop');else if(q==='0')ls.setItem(K,'phone');
var orig=null;
function metas(){return d.querySelectorAll('meta[name="viewport"]');}
function mode(){return ls.getItem(K)==='desktop'?'desktop':'phone';}
function apply(){var ms=metas(),i;for(i=0;i<ms.length;i++)if(ms[i].content!==W&&ms[i].content!==orig)orig=ms[i].content;
if(orig!==null){var want=mode()==='desktop'?W:orig;for(i=0;i<ms.length;i++)if(ms[i].content!==want)ms[i].content=want;}paint();}
var pill=null;
function paint(){if(!pill)return;var desk=mode()==='desktop';pill.textContent=desk?'Desktop \\u21c4 Phone':'Phone \\u21c4 Desktop';
var f=desk?Math.max(1,d.documentElement.clientWidth/(screen.width||390)):1;
pill.style.fontSize=(11*f)+'px';pill.style.padding=(4*f)+'px '+(9*f)+'px';pill.style.left=(66*f)+'px';pill.style.bottom=(26*f)+'px';}
function mount(){if(pill||!d.body)return;pill=d.createElement('button');pill.type='button';pill.setAttribute('data-dev-viewport-switch','');
pill.setAttribute('aria-label','Switch between phone and desktop layout (local development only)');
pill.style.cssText='position:fixed;z-index:2147483000;border:1px solid rgba(255,255,255,.35);border-radius:999px;background:#0a0a0a;color:#fff;font:600 11px/1.2 ui-sans-serif,system-ui,sans-serif;opacity:.72;cursor:pointer;box-shadow:0 1px 4px rgba(0,0,0,.25);-webkit-tap-highlight-color:transparent';
pill.onclick=function(){ls.setItem(K,mode()==='desktop'?'phone':'desktop');apply();};
d.body.appendChild(pill);paint();}
apply();
new MutationObserver(function(rs){for(var i=0;i<rs.length;i++){var r=rs[i];if(r.type==='attributes'?r.target.nodeName==='META':[].some.call(r.addedNodes,function(n){return n.nodeName==='META'}))return apply();}}).observe(d.documentElement,{childList:true,subtree:true,attributes:true,attributeFilter:['content']});
d.addEventListener('DOMContentLoaded',apply);
window.addEventListener('resize',paint);
if(d.readyState==='complete')mount();else window.addEventListener('load',mount);
}catch(e){}})();`;

export function DevViewportSwitch() {
  if (process.env.NODE_ENV === "production" || process.env.NEXT_PUBLIC_DEV_VIEWPORT_SWITCH !== "1") return null;
  return <script dangerouslySetInnerHTML={{ __html: SCRIPT }} />;
}
