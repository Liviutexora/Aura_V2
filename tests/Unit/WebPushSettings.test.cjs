const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const binding = '12345678-1234-4234-8234-123456789abc';
const id = '22345678-1234-4234-8234-123456789abc';

function element() {
    return {dataset:{}, hidden:false, disabled:false, textContent:'', listeners:new Map(), children:[],
        addEventListener(type, handler) { this.listeners.set(type, handler); },
        setAttribute(name, value) { this[name] = value; },
        append(child) { this.children.push(child); }, replaceChildren() { this.children = []; },
    };
}
function settings({state = 'pending', version = 3, expiresIn = 60000, storeFails = false} = {}) {
    const start = Date.parse('2026-11-30T12:00:00Z');
    let now = start, timerId = 0, permissions = 0;
    const timers = new Map(), requests = [], workerMessages = [], events = new Map(), workerEvents = new Map(), windowEvents = new Map();
    const nodes = Object.fromEntries(['status','progress','help','enable','disable','reset','global','devices'].map(name => [name, element()]));
    const section = element();
    section.querySelector = selector => nodes[selector.match(/data-push-(.+)\]/)[1]];
    const device = {id, binding_id:binding, endpoint_hash:'00'.repeat(32), status:state,
        challenge_expires_at:new Date(start + expiresIn).toISOString(), last_seen_at:new Date(start).toISOString()};
    const summary = {devices:state === 'disabled' ? [] : [device], push_enabled:state === 'active'};
    const document = {hidden:false, querySelector:selector => selector === '[data-push-settings]' ? section : {content:'csrf-test'},
        createElement:() => element(), addEventListener:(type, handler) => events.set(type, handler)};
    const registration = {active:{postMessage:(data, ports) => {
        workerMessages.push(data);
        if (data.type === 'AURA_PUSH_CAPABILITIES') ports[0].postMessage({version, enabled:true});
    }}, pushManager:{getSubscription:async () => ({endpoint:'https://fcm.googleapis.com/fcm/send/test', options:{},
        toJSON:() => ({endpoint:'https://fcm.googleapis.com/fcm/send/test', keys:{p256dh:'test', auth:'test'}}), unsubscribe:async () => true})}};
    class MessageChannel {
        constructor() {
            this.port1 = {close() {}};
            this.port2 = {postMessage:data => queueMicrotask(() => this.port1.onmessage({data}))};
        }
    }
    class ControlledDate extends Date { static now() { return now; } }
    const notification = {permission:'granted', requestPermission:async () => { permissions++; return 'granted'; }};
    const window = {AURA_PUSH:{enabled:true, devicesUrl:'/settings/push/devices', publicKeyUrl:'/push/public-key',
        storeUrl:'/push/subscriptions', preferencesUrl:'/settings/push/preferences'}, isSecureContext:true,
        PushManager:function () {}, Notification:notification, addEventListener:(type, handler) => windowEvents.set(type, handler)};
    const navigator = {userAgent:'Chrome', serviceWorker:{getRegistration:async () => registration,
        addEventListener:(type, handler) => workerEvents.set(type, handler)}};
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/aura/push.js'), 'utf8');
    vm.runInNewContext(source, {window, document, navigator, MessageChannel, Notification:notification, URL,
        location:{origin:'https://aura.test', href:'https://aura.test/settings'}, Date:ControlledDate, TextEncoder,
        crypto:{subtle:{digest:async () => new Uint8Array(32).buffer}}, matchMedia:() => ({matches:false}),
        atob:value => Buffer.from(value, 'base64').toString('binary'), queueMicrotask,
        setTimeout:(handler, delay) => { const key = ++timerId; timers.set(key, {handler, at:now + delay}); return key; },
        clearTimeout:key => timers.delete(key),
        fetch:async (url, options) => {
            requests.push({url, options});
            if (url === '/push/subscriptions' && options.method === 'POST') {
                if (storeFails) return {ok:false, status:503, json:async () => ({message:'transport_unavailable PRIVATE'})};
                device.status = 'pending'; summary.devices = [device];
                return {ok:true, json:async () => device};
            }
            return {ok:true, json:async () => url === '/push/public-key' ? {public_key:'BA'} : summary};
        },
    });
    async function flush() { for (let i=0; i<4; i++) await new Promise(setImmediate); }
    async function advance(milliseconds) {
        const end = now + milliseconds;
        while (true) {
            const next = [...timers].sort((a,b) => a[1].at-b[1].at)[0];
            if (!next || next[1].at > end) break;
            now = next[1].at; timers.delete(next[0]); next[1].handler(); await flush();
        }
        now = end; await flush();
    }
    return {nodes, section, summary, device, document, requests, timers, workerMessages, flush, advance,
        permissions:() => permissions, click:async () => { await nodes.enable.listeners.get('click')(); await flush(); },
        visible:async value => { document.hidden = !value; events.get('visibilitychange')(); await flush(); },
        focus:async () => { windowEvents.get('focus')(); await flush(); },
        logout:async () => { events.get('aura:notifications-cleared')(); await flush(); },
        inboxState:async state => { events.get('aura:notification-state')({detail:state}); await flush(); },
        workerMessage:async (origin = 'https://aura.test') => {
            workerEvents.get('message')({source:{scriptURL:origin + '/sw.js'}, data:{type:'AURA_PUSH_CONFIRMATION', subscription_id:id, binding_id:binding, status:'active'}});
            await flush();
        },
    };
}

test('reload restores pending from the server and polls every four seconds until active', async () => {
    const page = settings(); await page.flush();
    assert.equal(page.section.dataset.state, 'pending');
    assert.equal(page.nodes.status.textContent, 'Se activează notificările...');
    assert.equal(page.nodes.progress.hidden, false);
    assert.equal(page.permissions(), 0);
    const before = page.requests.length;
    page.device.status = 'active'; page.summary.push_enabled = true;
    await page.advance(4000);
    assert.equal(page.requests.length, before + 1);
    assert.equal(page.section.dataset.state, 'active');
    assert.equal(page.nodes.status.textContent, 'Notificări activate');
    assert.equal(page.nodes.progress.hidden, true);
    assert.equal(page.timers.size, 0);
    assert.equal(page.requests.some(request => request.options.method === 'POST'), false);
});

test('a reloaded already active device is green-state ready without polling or permission prompts', async () => {
    const page = settings({state:'active'}); await page.flush();
    assert.equal(page.section.dataset.state, 'active');
    assert.equal(page.timers.size, 0);
    assert.equal(page.permissions(), 0);
});

test('expiration ends polling and offers retry with no technical diagnostic', async () => {
    const page = settings({expiresIn:4000}); await page.flush(); await page.advance(4000);
    assert.equal(page.section.dataset.state, 'failed');
    assert.equal(page.nodes.status.textContent, 'Activarea notificărilor nu a reușit.');
    assert.equal(page.nodes.enable.textContent, 'Încearcă din nou');
    assert.equal(page.timers.size, 0);
});

test('hidden settings stop polling and foreground return immediately reconciles authoritative state', async () => {
    const page = settings(); await page.flush(); await page.visible(false);
    const requests = page.requests.length;
    await page.advance(8000);
    assert.equal(page.requests.length, requests);
    page.device.status = 'active';
    await page.visible(true);
    assert.equal(page.section.dataset.state, 'active');
    assert.equal(page.requests.length, requests + 1);
});

test('worker completion triggers immediate refresh while an external message cannot spoof activation', async () => {
    const page = settings(); await page.flush(); const requests = page.requests.length;
    page.device.status = 'active';
    await page.workerMessage('https://evil.example');
    assert.equal(page.requests.length, requests);
    assert.equal(page.section.dataset.state, 'pending');
    await page.workerMessage();
    assert.equal(page.section.dataset.state, 'active');
    assert.equal(page.requests.length, requests + 1);
});

test('explicit activation requests permission once and follows server pending state without sending a proof', async () => {
    const page = settings({state:'disabled'}); await page.flush();
    assert.equal(page.nodes.status.textContent, 'Notificări dezactivate');
    assert.equal(page.permissions(), 0);
    await page.click();
    assert.equal(page.permissions(), 1);
    assert.equal(page.section.dataset.state, 'pending');
    assert.equal(page.requests.filter(request => request.options.method === 'POST').length, 1);
    assert.equal(page.requests.some(request => request.url.endsWith('/confirm')), false);
});

test('activation errors display a generic failure and retry instead of server diagnostics', async () => {
    const page = settings({state:'disabled', storeFails:true}); await page.flush(); await page.click();
    assert.equal(page.section.dataset.state, 'failed');
    assert.equal(page.nodes.status.textContent, 'Activarea notificărilor nu a reușit.');
    assert.equal(page.nodes.enable.textContent, 'Încearcă din nou');
    assert.equal(page.nodes.status.textContent.includes('transport_unavailable'), false);
});

test('logout stops polling and ignores late worker confirmation', async () => {
    const page = settings(); await page.flush(); await page.logout(); const requests = page.requests.length;
    await page.advance(8000); await page.workerMessage();
    assert.equal(page.requests.length, requests);
    assert.equal(page.timers.size, 0);
    assert.equal(page.workerMessages.at(-1).type, 'AURA_PUSH_CLEAR');
});

test('an old worker cannot start activation until the existing PWA update is accepted', async () => {
    const page = settings({state:'disabled', version:2}); await page.flush(); await page.click();
    assert.equal(page.nodes.enable.disabled, true);
    assert.equal(page.permissions(), 0);
    assert.equal(page.requests.some(request => request.options.method === 'POST'), false);
});

test('read state updates are forwarded to the current worker binding and stop after logout', async () => {
    const page = settings({state:'active'}); await page.flush();
    await page.inboxState({unread_count:1, state_version:8});
    let update = page.workerMessages.at(-1);
    assert.equal(update.type, 'AURA_PUSH_STATE');
    assert.equal(update.binding_id, binding);
    assert.equal(update.unread_count, 1);
    await page.inboxState({unread_count:0, state_version:9});
    update = page.workerMessages.at(-1);
    assert.equal(update.type, 'AURA_PUSH_STATE');
    assert.equal(update.unread_count, 0);
    assert.equal(update.state_version, 9);
    await page.logout();
    const count = page.workerMessages.length;
    await page.inboxState({unread_count:2, state_version:10});
    assert.equal(page.workerMessages.length, count);
});
