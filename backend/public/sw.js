// Minimal service worker so browsers offer "Install app". It caches nothing: every request goes straight to the network,
// so the CRM always shows live data and a new deploy is picked up immediately.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));
self.addEventListener('fetch', (e) => e.respondWith(fetch(e.request)));
