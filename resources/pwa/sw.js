/*
 * Droids service worker. Served from /sw.js by PwaController so it can
 * control the whole site and is never cached by the browser or Cloudflare.
 *
 * - Built assets (/build/assets/*) have hashed names, so they are cached
 *   the first time they load and served from the cache after that. Each
 *   deploy gets a new version, which drops the caches of the last one.
 * - Pages always come from the network, so data is never stale; when the
 *   network is down, an offline page is shown instead.
 * - Everything else (API calls, Inertia JSON, webhooks) is left alone.
 */
const VERSION = '__VERSION__';
const STATIC = `droids-static-${VERSION}`;
const ASSETS = `droids-assets-${VERSION}`;
const PRECACHE = [
    '/offline.html',
    '/icons/icon-192.png',
    '/icons/icon-512.png',
    '/favicon.svg',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(STATIC)
            .then((cache) => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter(
                            (k) =>
                                k.startsWith('droids-') &&
                                k !== STATIC &&
                                k !== ASSETS,
                        )
                        .map((k) => caches.delete(k)),
                ),
            )
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (url.pathname.startsWith('/build/assets/')) {
        event.respondWith(
            caches.open(ASSETS).then(async (cache) => {
                const hit = await cache.match(request);
                if (hit) return hit;
                const res = await fetch(request);
                if (res.ok) void cache.put(request, res.clone());
                return res;
            }),
        );
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(
                async () =>
                    (await caches.match('/offline.html')) || Response.error(),
            ),
        );
    }
});
