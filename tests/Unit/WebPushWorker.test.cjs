const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function worker({retire = false, enabled = true, windows = [], openedClient = null, request = async () => jsonResponse(401)} = {}) {
    const events = new Map(), shown = [], badges = [], opened = [], closed = [];
    const requests = [];
    let retired = false;
    const self = {
        location: {origin:'https://aura.test'},
        navigator: {setAppBadge:async value => badges.push(value), clearAppBadge:async () => badges.push(0)},
        registration: {showNotification:async (title, options) => shown.push({title, options}),
            getNotifications:async () => [{tag:'aura-old', close:() => closed.push('aura')}, {tag:'other', close:() => closed.push('other')}],
            unregister:async () => { retired = true; }},
        clients: {matchAll:async () => windows, openWindow:async url => { opened.push(url); return openedClient; }},
        skipWaiting:async () => {},
        addEventListener: (type, handler) => { events.set(type, [...(events.get(type) || []), handler]); },
    };
    const source = fs.readFileSync(path.resolve(__dirname, '../../resources/pwa/sw.js'), 'utf8')
        .replace('__AURA_CACHE_NAME__', '"aura-pwa-test-v1"').replace('__AURA_CACHE_PREFIX__', '"aura-pwa-test-"')
        .replace('__AURA_RETIRE__', String(retire)).replace('__AURA_PUSH_ENABLED__', String(enabled));
    vm.runInNewContext(source, {self, URL, Response, Promise,
        fetch:async (url, options) => { requests.push({url, options}); return request(url, options); },
        caches:{keys:async () => [], delete:async () => true}});
    async function dispatch(type, fields) {
        const waiting = [];
        for (const handler of events.get(type) || []) handler({...fields, waitUntil:promise => waiting.push(promise)});
        await Promise.all(waiting);
    }
    return {shown, badges, opened, closed, requests, dispatch, get retired() { return retired; }};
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
