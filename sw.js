const CACHE='P.S Taborlupa Architectural Services-online-shell-v5';
const SHELL=['app.html','offline.html','assets/css/app.css','assets/js/app.js','manifest.json'];
self.addEventListener('install',e=>e.waitUntil(caches.open(CACHE).then(c=>c.addAll(SHELL)).then(()=>self.skipWaiting())));
self.addEventListener('activate',e=>e.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k!==CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim())));
self.addEventListener('fetch',e=>{
 const u=new URL(e.request.url);
 if(e.request.method!=='GET'||u.origin!==location.origin)return;
 if(SHELL.some(p=>u.pathname.endsWith('/'+p)||u.pathname==='/'+p)){
  e.respondWith(fetch(e.request).then(res=>{const copy=res.clone();caches.open(CACHE).then(c=>c.put(e.request,copy));return res;}).catch(()=>caches.match(e.request)));return;
 }
 if(e.request.mode==='navigate')e.respondWith(fetch(e.request).catch(()=>caches.match('offline.html')));
});
