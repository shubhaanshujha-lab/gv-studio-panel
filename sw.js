const V='gvs-v3',SHELL=['assets/style.css?v=3','assets/icon-192.png'];
self.addEventListener('install',e=>{e.waitUntil(caches.open(V).then(c=>c.addAll(SHELL)).then(()=>self.skipWaiting()))});
self.addEventListener('activate',e=>{e.waitUntil(caches.keys().then(k=>Promise.all(k.filter(x=>x!==V).map(x=>caches.delete(x)))).then(()=>self.clients.claim()))});
self.addEventListener('fetch',e=>{const r=e.request;if(r.method!=='GET')return;const u=new URL(r.url);if(u.origin!==location.origin||u.pathname.includes('/media/'))return;
 if(u.pathname.includes('/assets/')){e.respondWith(caches.match(r).then(c=>c||fetch(r)));return}
 e.respondWith(fetch(r).catch(()=>caches.match(r).then(c=>c||new Response('<meta charset=utf-8><body style="font-family:sans-serif;text-align:center;padding:3em;background:#06122e;color:#fff"><h2>ऑफ़लाइन / Offline</h2><p>इंटरनेट आने पर दोबारा खोलें</p>',{headers:{'Content-Type':'text/html; charset=utf-8'}}))))});
