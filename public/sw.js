// =============================================================================
// KNHRE Service Worker
// =============================================================================
// Strategy:
//   - HTML pages: network-first, fallback offline.html
//   - Static assets (CSS/JS/images): cache-first
//   - API/POST: network-only (ไม่ cache)
//   - Authenticated pages: ไม่ cache (อ่อนไหวต่อ session)
// =============================================================================

const CACHE_VERSION = 'knhre-v3';
const STATIC_CACHE = `${CACHE_VERSION}-static`;
const RUNTIME_CACHE = `${CACHE_VERSION}-runtime`;

// ทรัพยากรที่ pre-cache ตอน install
const PRECACHE_URLS = [
    'offline.html',
    'manifest.json',
    'assets/img/pwa-192.png',
    'assets/img/logo.png',
];

// ===== Install: pre-cache offline page + manifest =====
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(STATIC_CACHE)
            .then((cache) => cache.addAll(PRECACHE_URLS).catch(() => {}))
            .then(() => self.skipWaiting())
    );
});

// ===== Activate: cleanup old caches =====
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(
                keys.filter((k) => !k.startsWith(CACHE_VERSION)).map((k) => caches.delete(k))
            )
        ).then(() => self.clients.claim())
    );
});

// ===== Fetch: route by request type =====
self.addEventListener('fetch', (event) => {
    const req = event.request;

    // ข้าม non-GET (POST/PUT/DELETE)
    if (req.method !== 'GET') return;

    const url = new URL(req.url);

    // ข้าม cross-origin (CDN ดูแลตัวเองได้)
    if (url.origin !== self.location.origin) return;

    // ข้าม API endpoints + login (ไม่ cache content ที่ sensitive)
    if (url.pathname.includes('/api/') ||
        url.pathname.endsWith('/login') ||
        url.pathname.endsWith('/login.php') ||
        url.pathname.endsWith('/logout') ||
        url.pathname.endsWith('/logout.php') ||
        url.pathname.endsWith('/user_action.php')) {
        return;
    }

    // CSS/JS → network-first (เพื่อให้มือถือได้รับอัปเดต UI ทันทีไม่ค้างแคชเก่า)
    if (/\.(css|js)$/i.test(url.pathname)) {
        event.respondWith(networkFirstAsset(req));
        return;
    }

    // Images / Fonts → cache-first
    if (/\.(png|jpg|jpeg|webp|svg|ico|woff2?|ttf)$/i.test(url.pathname)) {
        event.respondWith(cacheFirst(req));
        return;
    }

    // HTML / page navigation → network-first with offline fallback
    if (req.mode === 'navigate' || req.headers.get('accept')?.includes('text/html')) {
        event.respondWith(networkFirst(req));
        return;
    }
});

async function networkFirstAsset(req) {
    try {
        const res = await fetch(req);
        if (res && res.status === 200) {
            const cache = await caches.open(RUNTIME_CACHE);
            cache.put(req, res.clone());
        }
        return res;
    } catch (e) {
        const cached = await caches.match(req);
        if (cached) return cached;
        return new Response('', { status: 504 });
    }
}

async function cacheFirst(req) {
    const cached = await caches.match(req);
    if (cached) return cached;
    try {
        const res = await fetch(req);
        if (res && res.status === 200) {
            const cache = await caches.open(RUNTIME_CACHE);
            cache.put(req, res.clone());
        }
        return res;
    } catch (e) {
        return new Response('', { status: 504 });
    }
}

async function networkFirst(req) {
    try {
        const res = await fetch(req);
        // ไม่ cache HTML ที่มี session (กัน leak ข้อมูลผู้ใช้)
        return res;
    } catch (e) {
        // offline fallback
        const cached = await caches.match(req);
        if (cached) return cached;
        const offline = await caches.match('offline.html');
        if (offline) return offline;
        return new Response('Offline', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
    }
}
