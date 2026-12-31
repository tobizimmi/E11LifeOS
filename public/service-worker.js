// Service worker: offline view of the shopping list, dashboard, tasks, inbox, meal plan, opened recipes and travel plans, and push notifications.
// - Built assets (/build/…) are cached on first use (their file names change with every build).
// - These pages are fetched from the network first; without a connection the last
//   loaded version is shown. Everything else always goes to the network.
// The page cache is cleared on the login/welcome pages (see resources/js/app.js).
const ASSET_CACHE = 'e11lifeos-assets-v1';
const PAGE_CACHE = 'e11lifeos-pages';
const OFFLINE_PAGES = ['shopping-list', 'dashboard', 'tasks', 'inbox', 'recipes', 'recipes/plan'];
// Travel plans of trips ("Offline plan") and recipes: kept once opened, to read on the road or in the kitchen without a connection.
const OFFLINE_PATTERNS = [/^recipes\/\d+$/, /^trips\/\d+\/itinerary$/];

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key.startsWith('e11lifeos-assets-') && key !== ASSET_CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

/**
 * A page without its styles and scripts is useless, so nothing about the cache may stand in the way: Safari
 * sometimes cannot open it, or gives back an answer that was never this file (a sign-in page of the network).
 */
async function asset(event) {
    const isFile = (response) => response.ok && !response.redirected && !(response.headers.get('Content-Type') || '').startsWith('text/html');
    let cache = null;

    try {
        cache = await caches.open(ASSET_CACHE);
        const cached = await cache.match(event.request);

        if (cached && isFile(cached)) {
            return cached;
        }
    } catch (error) {
        cache = null;
    }

    const response = await fetch(event.request).catch(() => fetch(event.request.url, { cache: 'reload', credentials: 'same-origin' }));

    if (cache && isFile(response)) {
        const copy = response.clone();
        event.waitUntil(cache.put(event.request, copy).catch(() => {}));
    }

    return response;
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const scope = self.registration.scope;

    if (request.method !== 'GET' || !request.url.startsWith(scope)) {
        return;
    }

    const path = request.url.slice(scope.length).split(/[?#]/)[0];

    if (path.startsWith('build/')) {
        event.respondWith(asset(event));

        return;
    }

    // Full page loads and wire:navigate fetches (both return the whole page).
    if ((OFFLINE_PAGES.includes(path) || OFFLINE_PATTERNS.some((pattern) => pattern.test(path))) && (request.mode === 'navigate' || request.headers.has('X-Livewire-Navigate'))) {
        event.respondWith(
            fetch(request)
                .then((response) => {
                    // Only pages (a PDF download of the travel plan must not replace it).
                    if (response.ok && !response.redirected && (response.headers.get('Content-Type') || '').startsWith('text/html')) {
                        const copy = response.clone();
                        caches.open(PAGE_CACHE).then((cache) => cache.put(scope + path, copy));
                    }

                    return response;
                })
                .catch(async () => (await caches.match(scope + path, { cacheName: PAGE_CACHE })) ?? Response.error()),
        );
    }
});

// Pushes carry the text encrypted (RFC 8291; the browser decrypts it), so it is shown even
// without a signed-in session. Empty pushes (older subscriptions, very long texts): fetch the
// texts from the app. Every push must show a notification (Safari revokes the permission otherwise).
self.addEventListener('push', (event) => {
    const scope = self.registration.scope;
    let payload = null;

    try {
        payload = event.data ? event.data.json() : null;
    } catch (e) {
        payload = null;
    }

    const messages = Array.isArray(payload?.messages) && payload.messages.length > 0
        ? Promise.resolve(payload.messages)
        : fetch(scope + 'push/pending', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : { messages: [] }))
            .catch(() => ({ messages: [] }))
            .then((data) => data.messages || []);

    event.waitUntil(
        messages.then((list) => {
            if (list.length === 0) {
                list = [{ title: 'E11LifeOS', body: '', url: scope, tag: 'e11-generic' }];
            }

            return Promise.all(list.map((message) => self.registration.showNotification(message.title, {
                body: message.body,
                tag: message.tag,
                icon: scope + 'icons/icon-192.png',
                badge: scope + 'icons/icon-192.png',
                data: { url: message.url, actions: message.actions || [] },
                // Buttons (e.g. "Yes, switch off"); phones without buttons open the page with them.
                actions: (message.actions || []).slice(0, 2).map((action, index) => ({ action: 'a' + index, title: action.label })),
            })));
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = event.notification.data?.url || self.registration.scope;
    const chosen = event.action ? (event.notification.data?.actions || [])[Number(event.action.slice(1))] : null;

    // A button: answer right away and confirm with a short notification.
    if (chosen) {
        event.waitUntil(
            fetch(chosen.url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then((response) => (response.ok ? response.json() : Promise.reject(response)))
                .then((data) => self.registration.showNotification(chosen.label, {
                    body: data.message || '',
                    tag: 'e11-answer',
                    icon: self.registration.scope + 'icons/icon-192.png',
                }))
                .catch(() => self.clients.openWindow(url)),
        );

        return;
    }

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            const open = windows.find((client) => client.url.startsWith(self.registration.scope));

            if (open) {
                return open.focus().then((client) => client.navigate(url));
            }

            return self.clients.openWindow(url);
        }),
    );
});
