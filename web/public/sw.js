'use strict';
// Never cache HTML, API requests, credentials, payments or account pages.
// Only the fixed public offline screen and explicitly allowlisted assets.
const CACHE='midgard-public-v6';
const ASSETS=['/offline.html','/assets/style.css','/assets/IRANSans.ttf','/assets/icon-192.png','/assets/icon-512.png','/assets/icon-maskable-512.png','/assets/apple-touch-icon.png','/assets/app.js','/manifest.webmanifest'];
self.addEventListener('install',event=>event.waitUntil(caches.open(CACHE).then(c=>c.addAll(ASSETS)).then(()=>self.skipWaiting())));
self.addEventListener('activate',event=>event.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k.startsWith('midgard-public-')&&k!==CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim())));
self.addEventListener('fetch',event=>{
 const r=event.request,u=new URL(r.url);
 if(r.method!=='GET'||u.origin!==self.location.origin)return;
 if(r.mode==='navigate'){event.respondWith(fetch(r).catch(()=>caches.match('/offline.html')));return;}
 if(ASSETS.includes(u.pathname)&&!u.search)event.respondWith(caches.match(r).then(v=>v||fetch(r)));
});
