// Minimal PWA Service Worker for KN Finance
// Never caches api.php so financial balance fluctuations are always fresh.
self.addEventListener('install', () => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', () => {
  // Pass-through to network by default
});
