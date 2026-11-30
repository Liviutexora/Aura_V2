const CACHE_NAME = __AURA_CACHE_NAME__;
const CACHE_PREFIX = __AURA_CACHE_PREFIX__;
const RETIRE = __AURA_RETIRE__;
const OFFLINE_URL = '/offline.html';
const STATIC_ASSETS = [
    OFFLINE_URL,
    '/assets/aura/pwa/icon-192.png',
    '/assets/aura/pwa/icon-512.png',
    '/assets/aura/pwa/icon-maskable-192.png',
    '/assets/aura/pwa/icon-maskable-512.png',
    '/assets/aura/pwa/apple-touch-icon.png',
];
const SENSITIVE_PREFIXES = ['/admin', '/login', '/register', '/forgot-password', '/reset-password', '/verify-email', '/mission-submissions/'];
const OFFLINE_NAVIGATIONS = [/^\/$/, /^\/dashboard\/?$/, /^\/opportunities(?:\/\d+)?\/?$/, /^\/projects(?:\/\d+)?\/?$/, /^\/missions(?:\/\d+)?\/?$/, /^\/referrals\/?$/, /^\/achievements\/?$/, /^\/wallet\/?$/, /^\/integrations\/?$/, /^\/subscriptions\/?$/, /^\/settings\/?$/];

function isSameOrigin(requestUrl) {
    return requestUrl.origin === self.location.origin;
}

function isSensitivePath(pathname) {
    return SENSITIVE_PREFIXES.some((prefix) => pathname === prefix || pathname.startsWith(`${prefix}/`));
}

function isAllowedOfflineNavigation(pathname) {
    return OFFLINE_NAVIGATIONS.some((pattern) => pattern.test(pathname));
}

self.addEventListener('install', (event) => {
    if (RETIRE) {
        event.waitUntil(self.skipWaiting());
        return;
    }

    event.waitUntil((async () => {
        const cache = await caches.open(CACHE_NAME);

        for (const asset of STATIC_ASSETS) {
            const response = await fetch(asset, {cache: 'no-store'});
            const contentType = response.headers.get('Content-Type') || '';
            const isExpectedContentType = asset.endsWith('.html')
                ? contentType.toLowerCase().includes('text/html')
                : contentType.toLowerCase().includes('image/png');

            if (!response.ok || !isExpectedContentType) {
                throw new Error(`The public PWA asset could not be cached: ${asset}`);
            }

            await cache.put(asset, response);
        }
    })());
});

self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(keys
            .filter((key) => key.startsWith(CACHE_PREFIX) && (RETIRE || key !== CACHE_NAME))
            .map((key) => caches.delete(key)));

        if (RETIRE) {
            await clearPushState();
            await self.registration.unregister();
        }
    })());
});

self.addEventListener('fetch', (event) => {
    if (RETIRE) {
        return;
    }

    const requestUrl = new URL(event.request.url);

    if (event.request.method !== 'GET' || !isSameOrigin(requestUrl) || event.request.mode !== 'navigate') {
        return;
    }

    if (isSensitivePath(requestUrl.pathname) || !isAllowedOfflineNavigation(requestUrl.pathname)) {
        return;
    }

    event.respondWith(fetch(event.request).catch(() => offlineResponse()));
});

async function offlineResponse() {
    try {
        if (await caches.has(CACHE_NAME)) {
            const response = await (await caches.open(CACHE_NAME)).match(OFFLINE_URL);
            const contentType = response?.headers.get('Content-Type') || '';

            if (response?.ok && contentType.toLowerCase().includes('text/html')) {
                return response;
            }
        }
    } catch {
        // Cache Storage may be unavailable. A generic response still keeps the request safe.
    }

    return new Response(
        '<!doctype html><html lang="ro"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>AURA offline</title><body><main><h1>AURA este momentan offline</h1><p>Verifică conexiunea la internet și încearcă din nou.</p></main></body></html>',
        {status: 503, headers: {'Content-Type': 'text/html; charset=UTF-8', 'Cache-Control': 'no-store'}},
    );
}


const PUSH_ENABLED = __AURA_PUSH_ENABLED__;
const PUSH_DATABASE = 'aura-push-v1';
const PUSH_VERSION = 3;
const BINDING_TIMEOUT = 1000;
let pushState;
let pushWork = Promise.resolve();

function serializePush(task) {
    const work = pushWork.then(task);
    pushWork = work.catch(() => {});
    return work;
}

async function bindingStore(value = undefined) {
    return new Promise(resolve => {
        let database, transaction, finished = false;
        const finish = (result, abort = false) => {
            if (finished) return;
            finished = true;
            clearTimeout(timer);
            if (abort) { try { transaction?.abort(); } catch {} }
            try { database?.close(); } catch {}
            resolve(result);
        };
        const timer = setTimeout(() => finish(undefined, true), BINDING_TIMEOUT);
        try {
            const opening = indexedDB.open(PUSH_DATABASE, 1);
            opening.onblocked = opening.onerror = () => finish(undefined, true);
            opening.onupgradeneeded = () => {
                if (finished) { try { opening.transaction?.abort(); } catch {} return; }
                try { opening.result.createObjectStore('state'); }
                catch {
                    try { opening.transaction?.abort(); } catch {}
                    finish(undefined, true);
                }
            };
            opening.onsuccess = () => {
                database = opening.result;
                if (finished) { database.close(); return; }
                database.onversionchange = () => database.close();
                try {
                    transaction = database.transaction('state', value === undefined ? 'readonly' : 'readwrite');
                    const store = transaction.objectStore('state');
                    const request = value === undefined ? store.get('binding') : (value === null ? store.delete('binding') : store.put(value, 'binding'));
                    let result;
                    request.onsuccess = () => { result = request.result; };
                    request.onerror = transaction.onerror = transaction.onabort = () => finish(undefined, true);
                    transaction.oncomplete = () => finish(result ?? null);
                } catch { finish(undefined, true); }
            };
        } catch { finish(undefined, true); }
    });
}

async function readBinding() {
    if (pushState === undefined) pushState = await bindingStore();
    return pushState ?? null;
}

async function saveBinding(value) {
    pushState = value;
    await bindingStore(value);
}

async function clearPushState() {
    await saveBinding(null);
    try { await self.navigator.clearAppBadge?.(); } catch {}
    for (const notification of await self.registration.getNotifications()) {
        if (notification.tag?.startsWith('aura-')) notification.close();
    }
}

function isPushClient(source) {
    if (!source?.url) return false;
    const url = new URL(source.url);
    return url.origin === self.location.origin && !/^\/(?:admin|login|register|reset-password|forgot-password|verify-email)(?:\/|$)/.test(url.pathname);
}

function isUuid(value) {
    return typeof value === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(value);
}

async function applyPushBadge(state, data) {
    if (!Number.isSafeInteger(data.state_version) || data.state_version < state.version
        || !Number.isSafeInteger(data.unread_count) || data.unread_count < 0) return;
    await saveBinding({binding_id:state.binding_id, version:data.state_version});
    try {
        if (data.unread_count === 0) await self.navigator.clearAppBadge?.();
        else await self.navigator.setAppBadge?.(data.unread_count);
    } catch {}
}

async function pushDeadline(operation, milliseconds) {
    let timer;
    try {
        return await Promise.race([operation, new Promise((resolve, reject) => {
            timer = setTimeout(() => reject(new Error('push_timeout')), milliseconds);
        })]);
    } finally { clearTimeout(timer); }
}

function notificationIdentity(notification, binding) {
    if (!notification.tag?.startsWith('aura-') || notification.tag.startsWith('aura-confirmation-')) return null;
    const data = notification.data || {};
    if ((data.source_binding_id || data.binding_id) !== binding) return null;
    const legacy = /^\/notifications\/([0-9a-f-]{36})\/open$/i.exec(data.url || '');
    const id = isUuid(data.notification_id) ? data.notification_id : (legacy && isUuid(legacy[1]) ? legacy[1] : null);
    return id && (notification.tag === 'aura-notification-' + binding + '-' + id || notification.tag === 'aura-' + id) ? id : null;
}

async function reconcileReadNotifications(state) {
    try {
        const notifications = await pushDeadline(self.registration.getNotifications(), 1500);
        const candidates = notifications.map(notification => ({notification, id:notificationIdentity(notification, state.binding_id)}))
            .filter(candidate => candidate.id);
        const ids = [...new Set(candidates.map(candidate => candidate.id))];
        let latest;
        for (let offset = 0; offset < ids.length; offset += 50) {
            const batch = ids.slice(offset, offset + 50);
            const url = new URL('/settings/push/reconcile', self.location.origin);
            url.searchParams.set('binding_id', state.binding_id);
            batch.forEach(id => url.searchParams.append('notification_ids[]', id));
            const controller = new AbortController();
            let result;
            try {
                result = await pushDeadline((async () => {
                    const response = await fetch(url.href, {credentials:'same-origin', cache:'no-store', redirect:'error',
                        signal:controller.signal, headers:{Accept:'application/json'}});
                    if (!response.ok) throw new Error('push_reconciliation');
                    return response.json();
                })(), 4000);
            } finally { controller.abort(); }
            if (result?.binding_id !== state.binding_id || !Array.isArray(result.read_ids)
                || result.read_ids.some(id => !isUuid(id) || !batch.includes(id))) return;
            const read = new Set(result.read_ids);
            candidates.filter(candidate => read.has(candidate.id)).forEach(candidate => candidate.notification.close());
            latest = result;
        }
        if (latest) await applyPushBadge(await readBinding(), latest);
    } catch {}
}

self.addEventListener('message', event => {
    if (!isPushClient(event.source)) return;
    if (event.data?.type === 'AURA_PUSH_CAPABILITIES') {
        event.ports[0]?.postMessage({version:PUSH_VERSION, enabled:PUSH_ENABLED && !RETIRE});
        return;
    }
    event.waitUntil(serializePush(async () => {
        const data = event.data || {};
        if (data.type === 'AURA_PUSH_CLEAR') { await clearPushState(); return; }
        if (!PUSH_ENABLED || RETIRE) return;
        const state = await readBinding();
        if (data.type === 'AURA_PUSH_BIND' && isUuid(data.binding_id)) {
            if (state?.binding_id !== data.binding_id) await saveBinding({binding_id:data.binding_id, version:0});
        }
        if (data.type === 'AURA_PUSH_STATE' && state?.binding_id === data.binding_id) {
            await applyPushBadge(state, data);
            await reconcileReadNotifications(state);
        }
    }));
});

async function confirmPushChallenge(data) {
    const base = self.location.origin + '/push/subscriptions/' + data.subscription_id;
    const contextUrl = base + '/confirmation?binding_id=' + encodeURIComponent(data.binding_id);
    const options = {credentials:'same-origin', cache:'no-store', redirect:'error', headers:{Accept:'application/json'}};
    try {
        for (let attempt = 0; attempt < 2; attempt++) {
            const contextResponse = await fetch(contextUrl, options);
            if (!contextResponse.ok) return false;
            const context = await contextResponse.json();
            if (context.binding_id !== data.binding_id) return false;
            if (context.status === 'active') return true;
            if (context.status !== 'pending' || typeof context.csrf_token !== 'string' || !context.csrf_token) return false;
            const response = await fetch(base + '/confirm', {...options, method:'POST',
                headers:{...options.headers, 'Content-Type':'application/json', 'X-CSRF-TOKEN':context.csrf_token},
                body:JSON.stringify({challenge:data.challenge, binding_id:data.binding_id})});
            if (response.ok) return (await response.json()).status === 'active';
            if (response.status !== 409 && response.status !== 419) return false;
        }
    } catch {}
    return false;
}

self.addEventListener('push', event => {
    if (RETIRE || !PUSH_ENABLED) return;
    event.waitUntil(serializePush(async () => {
        let data;
        try { data = event.data?.json(); } catch {}
        const state = await readBinding();
        const valid = data?.schema_version === 1 && isUuid(data.binding_id) && state?.binding_id === data.binding_id;
        const challenge = data?.schema_version === 1 && data.type === 'challenge' && isUuid(data.binding_id)
            && isUuid(data.subscription_id) && /^[0-9a-f]{64}$/.test(data.challenge || '');
        let url = '/notifications';
        const notificationId = valid && data.type === 'notification' && isUuid(data.notification_id) ? data.notification_id : null;
        const candidateId = data?.schema_version === 1 && data.type === 'notification' && isUuid(data.notification_id) ? data.notification_id : null;
        const candidateBinding = data?.schema_version === 1 && isUuid(data.binding_id) ? data.binding_id : null;
        if (notificationId && data.url === '/notifications/' + notificationId + '/open') url = data.url;
        if (challenge) url = '/settings';
        await self.registration.showNotification('AURA', {
            body:challenge ? 'Se activează notificările AURA.' : 'Ai o notificare nouă în AURA.',
            icon:'/assets/aura/pwa/icon-192.png', badge:'/assets/aura/pwa/icon-192.png',
            tag:challenge ? 'aura-confirmation-' + data.binding_id : (candidateId && candidateBinding
                ? 'aura-notification-' + candidateBinding + '-' + candidateId
                : 'aura-generic-' + (self.crypto?.randomUUID?.() || Date.now() + '-' + Math.random().toString(36).slice(2))),
            data:{url, binding_id: valid || challenge ? data.binding_id : null,
                notification_id:challenge ? null : candidateId, source_binding_id:candidateId ? candidateBinding : null},
        });
        if (notificationId) await applyPushBadge(state, data);
        if (challenge) {
            const confirmed = await confirmPushChallenge(data);
            if (confirmed) {
                const current = await readBinding();
                if (current?.binding_id !== data.binding_id) await saveBinding({binding_id:data.binding_id, version:0});
            }
            const windows = await self.clients.matchAll({type:'window', includeUncontrolled:true});
            for (const client of windows) {
                if (isPushClient(client)) {
                    client.postMessage({type:'AURA_PUSH_CONFIRMATION', subscription_id:data.subscription_id,
                        binding_id:data.binding_id, status:confirmed ? 'active' : 'pending'});
                }
            }
        }
    }));
});

async function navigatePushWindow(client, target) {
    try {
        if (!client || new URL(client.url).origin !== self.location.origin) return false;
        const navigated = await client.navigate(target.href);
        if (!navigated) return false;
        await navigated.focus();
        return true;
    } catch { return false; }
}

self.addEventListener('notificationclick', event => {
    event.notification.close();
    event.waitUntil(serializePush(async () => {
        const state = await readBinding();
        let path = event.notification.data?.url || '/notifications';
        const binding = event.notification.data?.binding_id;
        const initialConfirmation = path === '/settings' && !state && isUuid(binding);
        if (!PUSH_ENABLED || RETIRE || (!initialConfirmation && (!isUuid(binding) || binding !== state?.binding_id))) path = '/notifications';
        if (!/^\/(?:notifications(?:\/[0-9a-f-]{36}\/open)?|settings)$/.test(path)) path = '/notifications';
        const target = new URL(path, self.location.origin);
        const windows = await self.clients.matchAll({type:'window', includeUncontrolled:true});
        const eligible = windows.filter(isPushClient);
        const existing = eligible.find(client => client.url === target.href)
            || eligible.find(client => client.focused) || eligible[0];
        if (existing && await navigatePushWindow(existing, target)) return;
        const opened = await self.clients.openWindow(target.href);
        if (!opened || new URL(opened.url).origin !== self.location.origin) return;
        if (opened.url !== target.href) {
            await navigatePushWindow(opened, target);
        } else {
            await opened.focus();
        }
    }));
});

self.addEventListener('pushsubscriptionchange', event => {
    event.waitUntil(serializePush(async () => {
        await clearPushState();
        const windows = await self.clients.matchAll({type:'window'});
        windows.filter(isPushClient).forEach(client => client.postMessage({type:'AURA_PUSH_REACTIVATE'}));
    }));
});
