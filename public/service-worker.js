const CACHE_NAME = 'dompetku-static-v1';
const CACHE_PREFIX = 'dompetku-static-';
const PRECACHE_URLS = [
    '/offline.html',
    '/manifest.webmanifest',
    '/css/dompetku.css',
    '/js/dompetku.js',
    '/js/pwa-register.js',
    '/images/pwa-icon-192.png',
    '/images/pwa-icon-512.png',
];

self.addEventListener('install', event => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then(cache => cache.addAll(PRECACHE_URLS))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', event => {
    event.waitUntil(
        caches.keys()
            .then(cacheNames => Promise.all(
                cacheNames
                    .filter(cacheName => cacheName.startsWith(CACHE_PREFIX) && cacheName !== CACHE_NAME)
                    .map(cacheName => caches.delete(cacheName))
            ))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', event => {
    const request = event.request;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(async error => {
                const offlinePage = await caches.match('/offline.html');
                if (offlinePage) {
                    return offlinePage;
                }

                throw error;
            })
        );
        return;
    }

    const isStaticAsset = url.pathname.startsWith('/css/')
        || url.pathname.startsWith('/js/')
        || url.pathname.startsWith('/images/')
        || url.pathname === '/manifest.webmanifest';

    if (!isStaticAsset) {
        return;
    }

    event.respondWith(
        fetch(request)
            .then(response => {
                if (response.ok && response.type === 'basic') {
                    event.waitUntil(
                        caches.open(CACHE_NAME)
                            .then(cache => cache.put(request, response.clone()))
                    );
                }

                return response;
            })
            .catch(async error => {
                const cachedResponse = await caches.match(request);
                if (cachedResponse) {
                    return cachedResponse;
                }

                throw error;
            })
    );
});
