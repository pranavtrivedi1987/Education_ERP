'use strict';

const CACHE_NAME = 'education-erp-shell-v2';
const APP_SCOPE = new URL('./', self.registration.scope);
const SHELL_ASSETS = [
  'offline.html',
  'mobile.css',
  'app.js',
  'manifest.webmanifest',
  'icons/icon.svg'
].map((path) => new URL(path, APP_SCOPE).href);

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then((cache) => cache.addAll(SHELL_ASSETS))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  const url = new URL(request.url);
  if (request.method !== 'GET' || url.origin !== self.location.origin) return;

  if (request.mode === 'navigate') {
    // Never cache authenticated HTML, dashboards, reports, or form responses.
    event.respondWith(
      fetch(request).catch(() => caches.match(new URL('offline.html', APP_SCOPE).href))
    );
    return;
  }

  if (SHELL_ASSETS.includes(url.href)) {
    event.respondWith(
      caches.match(request).then((cached) => cached || fetch(request))
    );
  }
});
