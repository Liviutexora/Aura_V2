const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function worker({retire = false, enabled = true, windows = [], openedClient = null, request = async () => jsonResponse(401),
    indexedDB, notifications = null, clock = null} = {}) {
    const events = new Map(), shown = [], badges = [], opened = [], closed = [];
    const requests = [], visible = new Map();
    let retired = false;
    const self = {
        location: {origin:'https://aura.test'},
        navigator: {setAppBadge:async value => badges.push(value), clearAppBadge:async () => badges.push(0)},
        registration: {showNotification:async (title, options) => {
            shown.push({title, options});
            visible.set(options.tag, {tag:options.tag, data:options.data, close:() => { closed.push(options.tag); visible.delete(options.tag); }});
        },
            getNotifications:async () => [...(notifications || [{tag:'aura-old', close:() => closed.push('aura')}, {tag:'other', close:() => closed.push('other')}]), ...visible.values()],
            unregister:async () => { retired = true; }},
        clients: {matchAll:async () => windows, openWindow:async url => { opened.push(url); return openedClient; }},
        skipWaiting:async () => {},
        addEventListener: (type, handler) => { events.set(type, [...(events.get(type) || []), handler]); },
    };
    const source = fs.readFileSync(path.resolve(__dirname, '../../resources/pwa/sw.js'), 'utf8')
        .replace('__AURA_CACHE_NAME__', '"aura-pwa-test-v1"').replace('__AURA_CACHE_PREFIX__', '"aura-pwa-test-"')
        .replace('__AURA_RETIRE__', String(retire)).replace('__AURA_PUSH_ENABLED__', String(enabled));
    vm.runInNewContext(source, {self, URL, Response, Promise, AbortController, indexedDB,
        setTimeout:clock?.setTimeout || setTimeout, clearTimeout:clock?.clearTimeout || clearTimeout,
        fetch:async (url, options) => { requests.push({url, options}); return request(url, options); },
        caches:{keys:async () => [], delete:async () => true}});
    async function dispatch(type, fields) {
        const waiting = [];
        for (const handler of events.get(type) || []) handler({...fields, waitUntil:promise => waiting.push(promise)});
        await Promise.all(waiting);
    }
    return {shown, badges, opened, closed, requests, visible, dispatch, get retired() { return retired; }};
}

const binding = '12345678-1234-4234-8234-123456789abc';
const notification = '22345678-1234-4234-8234-123456789abc';
const message = data => ({data, source:{url:'https://aura.test/settings'}});
const push = data => ({data:{json:() => data}});
const payload = extra => ({schema_version:1, type:'notification', binding_id:binding, notification_id:notification,
    state_version:4, unread_count:3, url:'/notifications/' + notification + '/open', ...extra});

test('worker displays only generic content and a server count for its bound device', async () => {
    const sw = worker();
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('push', push(payload({title:'Private customer name', body:'Private amount'})));
    assert.equal(sw.shown[0].title, 'AURA');
    assert.equal(sw.shown[0].options.body, 'Ai o notificare nouă în AURA.');
    assert.equal(sw.shown[0].options.data.url, '/notifications/' + notification + '/open');
    assert.deepEqual(sw.badges, [3]);
});

test('an older count cannot overwrite a newer foreground state', async () => {
    const sw = worker();
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:binding, state_version:10, unread_count:0}));
    await sw.dispatch('push', push(payload({state_version:9, unread_count:6})));
    assert.deepEqual(sw.badges, [0]);
});

test('logout clears only AURA notifications and old account payload cannot restore its badge or target', async () => {
    const sw = worker();
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('message', message({type:'AURA_PUSH_CLEAR'}));
    await sw.dispatch('push', push(payload({state_version:12, unread_count:99})));
    assert.deepEqual(sw.closed, ['aura']);
    assert.deepEqual(sw.badges, [0]);
    assert.equal(sw.shown[0].options.data.url, '/notifications');
});

test('click rejects external paths and does not mutate notification read state', async () => {
    const sw = worker();
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('notificationclick', {notification:{close() {}, data:{url:'https://evil.example/admin', binding_id:binding}}});
    assert.deepEqual(sw.opened, ['https://aura.test/notifications']);
});

test('retirement removes AURA push state and disables push without caching private requests', async () => {
    const sw = worker({retire:true});
    await sw.dispatch('activate', {});
    await sw.dispatch('push', push(payload({})));
    let intercepted = false;
    await sw.dispatch('fetch', {request:{url:'https://aura.test/notifications', method:'GET', mode:'navigate'},
        respondWith() { intercepted = true; }});
    assert.equal(sw.retired, true);
    assert.equal(sw.shown.length, 0);
    assert.equal(intercepted, false);
    assert.deepEqual(sw.closed, ['aura']);
});

test('regular worker bypasses JSON and notification center navigation', async () => {
    const sw = worker();
    let intercepted = false;
    for (const request of [
        {url:'https://aura.test/notifications/count', method:'GET', mode:'cors'},
        {url:'https://aura.test/notifications', method:'GET', mode:'navigate'},
        {url:'https://aura.test/resources', method:'GET', mode:'navigate'},
        {url:'https://aura.test/resources/22345678-1234-4234-8234-123456789abc/view', method:'GET', mode:'navigate'},
        {url:'https://aura.test/resources/22345678-1234-4234-8234-123456789abc/download', method:'GET', mode:'navigate'},
        {url:'https://aura.test/push/subscriptions', method:'POST', mode:'cors'},
    ]) await sw.dispatch('fetch', {request, respondWith() { intercepted = true; }});
    assert.equal(intercepted, false);
});

test('activation proof can arrive before the HTTP binding response without persisting its token', async () => {
    const sw = worker();
    await sw.dispatch('push', push({schema_version:1, type:'challenge', binding_id:binding,
        subscription_id:notification, challenge:'a'.repeat(64)}));
    assert.equal(sw.shown[0].options.body, 'Se activează notificările AURA.');
    assert.equal(sw.shown[0].options.data.url, '/settings');
    assert.equal(JSON.stringify(sw.shown[0].options).includes('a'.repeat(64)), false);
    assert.deepEqual(sw.badges, []);
});

function windowClient(path, {navigationFails = false, navigationReturnsNull = false} = {}) {
    const navigated = [], focused = [], messages = [];
    const client = {url:new URL(path, 'https://aura.test').href, navigated, focused, messages,
        postMessage:data => messages.push(data),
        navigate:async url => {
            navigated.push(url);
            if (navigationFails) throw new Error('window closed');
            if (navigationReturnsNull) return null;
            client.url = url;
            return client;
        },
        focus:async () => { focused.push(client.url); return client; },
    };
    return client;
}

async function clickPush(sw, data = payload({})) {
    await sw.dispatch('push', push(data));
    await sw.dispatch('notificationclick', {notification:{close() {}, data:sw.shown.at(-1).options.data}});
}

test('notification click navigates the existing settings window to the authorized inbox resolver', async () => {
    const client = windowClient('/settings');
    const sw = worker({windows:[client]});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await clickPush(sw);
    assert.deepEqual(client.navigated, ['https://aura.test/notifications/' + notification + '/open']);
    assert.deepEqual(client.focused, client.navigated);
    assert.deepEqual(sw.opened, []);
});

function jsonResponse(status, body = {}) {
    return {ok:status >= 200 && status < 300, status, json:async () => body};
}
const challengePayload = () => ({schema_version:1, type:'challenge', binding_id:binding,
    subscription_id:notification, challenge:'a'.repeat(64)});

test('worker confirms with session cookies and fresh CSRF without any settings window or binding response', async () => {
    const sw = worker({request:async (url, options) => options.method === 'POST' ? jsonResponse(200, {status:'active'})
        : jsonResponse(200, {status:'pending', binding_id:binding, csrf_token:'csrf-memory-only'})});
    await sw.dispatch('push', push(challengePayload()));
    assert.equal(sw.requests.length, 2);
    assert.equal(sw.requests[0].url, 'https://aura.test/push/subscriptions/' + notification + '/confirmation?binding_id=' + binding);
    const post = sw.requests[1];
    assert.equal(post.url, 'https://aura.test/push/subscriptions/' + notification + '/confirm');
    assert.equal(post.options.credentials, 'same-origin');
    assert.equal(post.options.cache, 'no-store');
    assert.equal(post.options.redirect, 'error');
    assert.equal(post.options.headers['X-CSRF-TOKEN'], 'csrf-memory-only');
    assert.deepEqual(JSON.parse(post.options.body), {challenge:'a'.repeat(64), binding_id:binding});
    assert.equal(JSON.stringify(sw.shown).includes('a'.repeat(64)), false);
    assert.equal(JSON.stringify(sw.shown).includes('csrf-memory-only'), false);
    await sw.dispatch('push', push(payload({})));
    assert.equal(sw.shown.at(-1).options.data.url, '/notifications/' + notification + '/open');
});

test('a reloaded settings page is notified of server confirmation without receiving the proof', async () => {
    const client = windowClient('/settings');
    const sw = worker({windows:[client], request:async (url, options) => options.method === 'POST' ? jsonResponse(200, {status:'active'})
        : jsonResponse(200, {status:'pending', binding_id:binding, csrf_token:'test-csrf'})});
    await sw.dispatch('push', push(challengePayload()));
    assert.equal(client.messages.length, 1);
    assert.equal(client.messages[0].type, 'AURA_PUSH_CONFIRMATION');
    assert.equal(client.messages[0].status, 'active');
    assert.equal(JSON.stringify(client.messages).includes('a'.repeat(64)), false);
    assert.equal(JSON.stringify(client.messages).includes('test-csrf'), false);
});

test('a competing legacy page confirmation is acknowledged only after an authorized active state read', async () => {
    let reads = 0;
    const client = windowClient('/settings');
    const sw = worker({windows:[client], request:async (url, options) => options.method === 'POST' ? jsonResponse(409)
        : jsonResponse(200, {status:++reads === 1 ? 'pending' : 'active', binding_id:binding, csrf_token:'test-csrf'})});
    await sw.dispatch('push', push(challengePayload()));
    assert.equal(sw.requests.length, 3);
    assert.equal(sw.requests.filter(request => request.options.method === 'POST').length, 1);
    assert.equal(client.messages[0].status, 'active');
});

test('expired revoked foreign or unauthenticated bindings cannot reach the confirmation POST', async () => {
    for (const code of [401,403,404,409]) {
        const sw = worker({request:async () => jsonResponse(code)});
        await sw.dispatch('push', push(challengePayload()));
        assert.equal(sw.requests.length, 1);
        assert.equal(sw.requests[0].options.method, undefined);
        await sw.dispatch('push', push(payload({})));
        assert.equal(sw.shown.at(-1).options.data.url, '/notifications');
    }
});

test('logout after CSRF bootstrap rejects the POST and cannot restore the old binding', async () => {
    const sw = worker({request:async (url, options) => options.method === 'POST' ? jsonResponse(401)
        : jsonResponse(200, {status:'pending', binding_id:binding, csrf_token:'test-csrf'})});
    await sw.dispatch('push', push(challengePayload()));
    assert.equal(sw.requests.length, 2);
    await sw.dispatch('push', push(payload({})));
    assert.equal(sw.shown.at(-1).options.data.url, '/notifications');
});

test('a rotated CSRF token is refreshed once without weakening POST protection', async () => {
    let reads = 0, posts = 0;
    const sw = worker({request:async (url, options) => options.method === 'POST'
        ? jsonResponse(++posts === 1 ? 419 : 200, {status:'active'})
        : jsonResponse(200, {status:'pending', binding_id:binding, csrf_token:'csrf-' + ++reads})});
    await sw.dispatch('push', push(challengePayload()));
    const confirmations = sw.requests.filter(request => request.options.method === 'POST');
    assert.equal(confirmations.length, 2);
    assert.equal(confirmations[0].options.headers['X-CSRF-TOKEN'], 'csrf-1');
    assert.equal(confirmations[1].options.headers['X-CSRF-TOKEN'], 'csrf-2');
});

test('a mismatched binding or failed network cannot leak a challenge to a page or another origin', async () => {
    for (const request of [async () => jsonResponse(200, {status:'pending', binding_id:notification, csrf_token:'test-csrf'}),
        async () => { throw new Error('network'); }]) {
        const sw = worker({request});
        await sw.dispatch('push', push(challengePayload()));
        assert.equal(sw.requests.length, 1);
        assert.equal(new URL(sw.requests[0].url).origin, 'https://aura.test');
        assert.equal(sw.requests[0].options.redirect, 'error');
        assert.equal(JSON.stringify(sw.shown).includes('a'.repeat(64)), false);
    }
});

test('openWindow returning a reused Windows PWA at settings is explicitly navigated', async () => {
    const client = windowClient('/settings');
    const sw = worker({openedClient:client});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await clickPush(sw);
    assert.deepEqual(sw.opened, ['https://aura.test/notifications/' + notification + '/open']);
    assert.deepEqual(client.navigated, sw.opened);
    assert.deepEqual(client.focused, sw.opened);
});

test('an existing resolver window is navigated again so server authorization is rechecked', async () => {
    const client = windowClient('/notifications/' + notification + '/open');
    const sw = worker({windows:[client]});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await clickPush(sw);
    assert.deepEqual(client.navigated, ['https://aura.test/notifications/' + notification + '/open']);
    assert.deepEqual(client.focused, client.navigated);
    assert.deepEqual(sw.opened, []);
});

test('a newly opened window already at the requested URL is focused without a redundant navigation', async () => {
    const client = windowClient('/notifications/' + notification + '/open');
    const sw = worker({openedClient:client});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await clickPush(sw);
    assert.deepEqual(client.focused, sw.opened);
    assert.deepEqual(client.navigated, []);
});

test('without a window a linked notification opens its resolver and one without a link opens the center', async () => {
    const sw = worker();
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await clickPush(sw);
    await clickPush(sw, payload({url:'/notifications'}));
    assert.deepEqual(sw.opened, ['https://aura.test/notifications/' + notification + '/open', 'https://aura.test/notifications']);
});

test('an unlinked notification navigates an existing window to the notification center', async () => {
    const client = windowClient('/settings');
    const sw = worker({windows:[client]});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await clickPush(sw, payload({url:'/notifications'}));
    assert.deepEqual(client.navigated, ['https://aura.test/notifications']);
    assert.deepEqual(client.focused, client.navigated);
});

test('device confirmation opens settings before and after the initial binding response', async () => {
    for (const bound of [false, true]) {
        const client = windowClient('/dashboard');
        const sw = worker({windows:[client]});
        if (bound) await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
        await clickPush(sw, {schema_version:1, type:'challenge', binding_id:binding,
            subscription_id:notification, challenge:'a'.repeat(64)});
        assert.deepEqual(client.navigated, ['https://aura.test/settings']);
        assert.deepEqual(client.focused, client.navigated);
    }
});

test('a clicked old account notification navigates only to the current account center', async () => {
    const client = windowClient('/dashboard');
    const sw = worker({windows:[client]});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('push', push(payload({})));
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:notification}));
    await sw.dispatch('notificationclick', {notification:{close() {}, data:sw.shown[0].options.data}});
    assert.deepEqual(client.navigated, ['https://aura.test/notifications']);
});

test('navigation rejection or a disappearing client falls back to opening the validated destination', async () => {
    for (const options of [{navigationFails:true}, {navigationReturnsNull:true}]) {
        const client = windowClient('/settings', options);
        const sw = worker({windows:[client]});
        await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
        await clickPush(sw);
        assert.deepEqual(sw.opened, ['https://aura.test/notifications/' + notification + '/open']);
    }
});

test('external and admin windows are not reused and same-origin lookalike destinations are rejected', async () => {
    const external = windowClient('https://evil.example/settings'), admin = windowClient('/admin/users');
    const sw = worker({windows:[external, admin]});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    for (const url of ['//evil.example', '/dashboard', '/notifications/../admin', '/notifications?next=evil', '/settings#private']) {
        await sw.dispatch('notificationclick', {notification:{close() {}, data:{url, binding_id:binding}}});
    }
    assert.deepEqual(sw.opened, Array(5).fill('https://aura.test/notifications'));
    assert.deepEqual(external.navigated, []);
    assert.deepEqual(admin.navigated, []);
});

function controlledClock() {
    let sequence = 0;
    const timers = new Map();
    return {
        setTimeout:(handler, delay) => { const id = ++sequence; timers.set(id, {handler, delay}); return id; },
        clearTimeout:id => timers.delete(id),
        fire:milliseconds => {
            for (const [id, timer] of [...timers]) {
                if (timer.delay <= milliseconds) { timers.delete(id); timer.handler(); }
            }
        },
        get pending() { return timers.size; },
    };
}
async function flushMicrotasks() { for (let step = 0; step < 25; step++) await Promise.resolve(); }

function bindingDatabase({stallOpen = false, stallTransaction = false, blocked = false, aborted = false, initial = {binding_id:binding, version:0}} = {}) {
    const openings = [], writes = [];
    let closed = 0, aborts = 0;
    const database = {
        close:() => { closed++; },
        transaction:() => {
            const transaction = {
                abort:() => { aborts++; transaction.onabort?.(); },
                objectStore:() => ({
                    get:() => request(initial),
                    put:value => { writes.push(value); return request(value); },
                    delete:() => request(null),
                }),
            };
            function request(value) {
                const result = {result:value};
                queueMicrotask(() => {
                    result.onsuccess?.();
                    if (aborted) transaction.onabort?.();
                    else if (!stallTransaction) transaction.oncomplete?.();
                });
                return result;
            }
            return transaction;
        },
    };
    return {indexedDB:{open:() => {
        const opening = {result:database}; openings.push(opening);
        if (!stallOpen) queueMicrotask(() => blocked ? opening.onblocked?.() : opening.onsuccess?.());
        return opening;
    }}, openings, writes, get closed() { return closed; }, get aborts() { return aborts; }};
}

test('unavailable IndexedDB displays a safe generic notification without an AURA window', async () => {
    const sw = worker({indexedDB:{open() { throw new Error('unavailable'); }}});
    await sw.dispatch('push', push(payload({title:'Private person', body:'Private amount'})));
    assert.equal(sw.shown.length, 1);
    assert.equal(sw.shown[0].options.data.url, '/notifications');
    assert.equal(sw.shown[0].options.data.binding_id, null);
    assert.equal(JSON.stringify(sw.shown).includes('Private'), false);
    assert.deepEqual(sw.opened, []);
    assert.deepEqual(sw.badges, []);
});

for (const scenario of ['open', 'transaction', 'blocked', 'abort']) {
    test('IndexedDB ' + scenario + ' cannot indefinitely delay showNotification or the following push', async () => {
        const clock = controlledClock();
        const storage = bindingDatabase({stallOpen:scenario === 'open', stallTransaction:scenario === 'transaction',
            blocked:scenario === 'blocked', aborted:scenario === 'abort'});
        const sw = worker({indexedDB:storage.indexedDB, clock});
        const first = sw.dispatch('push', push(payload({})));
        await flushMicrotasks();
        if (['open','transaction'].includes(scenario)) {
            assert.equal(sw.shown.length, 0);
            clock.fire(1000);
        }
        await first;
        assert.equal(sw.shown[0].options.data.url, '/notifications');
        if (scenario === 'transaction') assert.ok(storage.aborts > 0);
        if (scenario === 'open') {
            storage.openings[0].onsuccess();
            assert.equal(storage.closed, 1);
            assert.equal(storage.writes.length, 0);
        }
        const second = sw.dispatch('push', push(payload({notification_id:'32345678-1234-4234-8234-123456789abc'})));
        await flushMicrotasks(); clock.fire(1000); await second;
        assert.equal(sw.shown.length, 2);
        assert.notEqual(sw.shown[0].options.tag, sw.shown[1].options.tag);
        assert.equal(clock.pending, 0);
    });
}

test('a persisted binding is restored and an unread count is updated without any open windows', async () => {
    const storage = bindingDatabase();
    const sw = worker({indexedDB:storage.indexedDB});
    await sw.dispatch('push', push(payload({})));
    assert.equal(sw.shown[0].options.data.url, '/notifications/' + notification + '/open');
    assert.deepEqual(sw.badges, [3]);
    assert.equal(storage.writes.length, 1);
    assert.ok(storage.closed >= 2);
});

test('successive generic notifications have distinct tags and the same opaque notification is deduplicated', async () => {
    const sw = worker();
    await sw.dispatch('push', push(payload({})));
    const first = sw.shown[0].options.tag;
    await sw.dispatch('push', push(payload({notification_id:'32345678-1234-4234-8234-123456789abc'})));
    assert.equal(sw.visible.size, 2);
    await sw.dispatch('push', push(payload({})));
    assert.equal(sw.shown.at(-1).options.tag, first);
    assert.equal(sw.visible.size, 2);
    await sw.dispatch('push', push({}));
    await sw.dispatch('push', push({}));
    assert.equal(sw.visible.size, 4);
});

test('confirmation tags cannot replace ordinary or generic notifications and confirmation retries deduplicate', async () => {
    const sw = worker();
    await sw.dispatch('push', push(payload({})));
    await sw.dispatch('push', push(challengePayload()));
    assert.equal(sw.visible.size, 2);
    assert.equal(sw.shown.at(-1).options.tag, 'aura-confirmation-' + binding);
    await sw.dispatch('push', push(challengePayload()));
    assert.equal(sw.visible.size, 2);
});

const nextNotification = '32345678-1234-4234-8234-123456789abc';
const foreignBinding = '42345678-1234-4234-8234-123456789abc';
function readResponse(ids, extra = {}) {
    return jsonResponse(200, {binding_id:binding, read_ids:ids, state_version:8, unread_count:1, ...extra});
}

test('individual reading closes only server-confirmed read notifications for the active device and account', async () => {
    const sw = worker({request:async url => url.includes('/reconcile?') ? readResponse([notification]) : jsonResponse(401)});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('push', push(payload({})));
    const readTag = sw.shown.at(-1).options.tag;
    await sw.dispatch('push', push(payload({notification_id:nextNotification})));
    await sw.dispatch('push', push(payload({binding_id:foreignBinding})));
    await sw.dispatch('push', push(challengePayload()));
    await sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:binding, state_version:8, unread_count:1, read_ids:[nextNotification]}));
    assert.deepEqual(sw.closed, [readTag]);
    assert.equal(sw.visible.size, 3);
    const request = sw.requests.find(request => request.url.includes('/reconcile?'));
    const url = new URL(request.url);
    assert.deepEqual(url.searchParams.getAll('notification_ids[]'), [notification, nextNotification]);
    assert.equal(url.searchParams.get('binding_id'), binding);
    assert.equal(request.options.credentials, 'same-origin');
    assert.equal(request.options.redirect, 'error');
    assert.equal(request.options.cache, 'no-store');
    assert.equal(sw.badges.at(-1), 1);
});

test('mark all closes all verified read notifications including a generic fallback and leaves other accounts and confirmations intact', async () => {
    const sw = worker({request:async url => url.includes('/reconcile?')
        ? readResponse([notification, nextNotification], {unread_count:0}) : jsonResponse(401)});
    await sw.dispatch('push', push(payload({})));
    const genericTag = sw.shown.at(-1).options.tag;
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('push', push(payload({notification_id:nextNotification})));
    const nextTag = sw.shown.at(-1).options.tag;
    await sw.dispatch('push', push(payload({binding_id:foreignBinding})));
    await sw.dispatch('push', push(challengePayload()));
    await sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:binding, state_version:8, unread_count:0}));
    assert.deepEqual(sw.closed, [genericTag, nextTag]);
    assert.equal(sw.visible.size, 2);
    assert.equal(sw.badges.at(-1), 0);
});

test('legacy bound notification tags can be selectively reconciled after the worker update', async () => {
    const closed = [];
    const legacy = {tag:'aura-' + notification, data:{binding_id:binding, url:'/notifications/' + notification + '/open'}, close:() => closed.push(notification)};
    const sw = worker({notifications:[legacy], request:async () => readResponse([notification])});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:binding, state_version:8, unread_count:1}));
    assert.deepEqual(closed, [notification]);
});

for (const scenario of ['wrong binding', 'unrequested id', 'unauthorized', 'failed network']) {
    test('read reconciliation refuses ' + scenario + ' without closing any notification', async () => {
        const sw = worker({request:async () => {
            if (scenario === 'failed network') throw new Error('offline');
            if (scenario === 'unauthorized') return jsonResponse(401);
            return readResponse([scenario === 'unrequested id' ? nextNotification : notification],
                scenario === 'wrong binding' ? {binding_id:foreignBinding} : {});
        }});
        await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
        await sw.dispatch('push', push(payload({})));
        await sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:binding, state_version:8, unread_count:1}));
        assert.deepEqual(sw.closed, []);
        assert.equal(sw.visible.size, 1);
    });
}

test('a stalled reconciliation request times out without blocking the next push', async () => {
    const clock = controlledClock();
    const sw = worker({clock, request:async () => new Promise(() => {})});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('push', push(payload({})));
    const update = sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:binding, state_version:8, unread_count:1}));
    await flushMicrotasks(); clock.fire(4000); await update;
    await sw.dispatch('push', push(payload({notification_id:nextNotification, state_version:9})));
    assert.equal(sw.visible.size, 2);
    assert.deepEqual(sw.closed, []);
    assert.equal(clock.pending, 0);
});

test('a stale state from another account or an admin window cannot reconcile current notifications', async () => {
    const sw = worker({request:async () => readResponse([notification])});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('push', push(payload({})));
    await sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:foreignBinding, state_version:8, unread_count:0}));
    await sw.dispatch('message', {source:{url:'https://evil.example/settings'}, data:{type:'AURA_PUSH_STATE', binding_id:binding, state_version:8, unread_count:0}});
    await sw.dispatch('message', {source:{url:'https://aura.test/admin'}, data:{type:'AURA_PUSH_STATE', binding_id:binding, state_version:8, unread_count:0}});
    assert.equal(sw.requests.length, 0);
    assert.deepEqual(sw.closed, []);
});

test('older reconciliation counts cannot overwrite a more recent foreground badge', async () => {
    const sw = worker({request:async () => readResponse([notification], {state_version:7, unread_count:5})});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('push', push(payload({})));
    await sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:binding, state_version:10, unread_count:0}));
    assert.equal(sw.badges.at(-1), 0);
    assert.equal(sw.closed.length, 1);
});

test('worker advertises the upgraded reconciliation capability', async () => {
    const sw = worker();
    const replies = [];
    await sw.dispatch('message', {...message({type:'AURA_PUSH_CAPABILITIES'}), ports:[{postMessage:reply => replies.push(reply)}]});
    assert.equal(replies[0].version, 3);
    assert.equal(replies[0].enabled, true);
});

test('a stalled binding write is bounded and cannot hold later push events indefinitely', async () => {
    const clock = controlledClock();
    const storage = bindingDatabase({stallTransaction:true});
    const sw = worker({indexedDB:storage.indexedDB, clock});
    const bindingMessage = sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await flushMicrotasks(); clock.fire(1000); await flushMicrotasks(); clock.fire(1000); await bindingMessage;
    const delivery = sw.dispatch('push', push(payload({})));
    await flushMicrotasks();
    assert.equal(sw.shown.length, 1);
    clock.fire(1000); await delivery;
    assert.equal(sw.shown[0].options.data.url, '/notifications/' + notification + '/open');
    assert.ok(storage.aborts > 0);
    assert.equal(clock.pending, 0);
});

test('reconciliation batches over fifty notifications without closing any unrelated tag', async () => {
    const closed = [];
    const ids = Array.from({length:51}, (_, index) => '52345678-1234-4234-8234-' + index.toString(16).padStart(12, '0'));
    const notifications = ids.map(id => ({tag:'aura-notification-' + binding + '-' + id,
        data:{notification_id:id, source_binding_id:binding}, close:() => closed.push(id)}));
    notifications.push({tag:'aura-another-feature', data:{notification_id:ids[0], binding_id:binding}, close:() => closed.push('unrelated')});
    const sw = worker({notifications, request:async url => readResponse(new URL(url).searchParams.getAll('notification_ids[]'), {unread_count:0})});
    await sw.dispatch('message', message({type:'AURA_PUSH_BIND', binding_id:binding}));
    await sw.dispatch('message', message({type:'AURA_PUSH_STATE', binding_id:binding, state_version:8, unread_count:0}));
    assert.equal(sw.requests.length, 2);
    assert.deepEqual(closed, ids);
});
