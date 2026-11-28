(() => {
    'use strict';
    const widget = document.querySelector('[data-notification-widget]');
    if (!widget) return;
    const panel = widget.querySelector('#notification-panel');
    const toggle = widget.querySelector('[data-notification-toggle]');
    const center = document.querySelector('[data-notification-center]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const interval = Math.max(60, Number(widget.dataset.pollSeconds) || 60) * 1000;
    const channel = 'BroadcastChannel' in window ? new BroadcastChannel('aura-inbox-invalidation') : null;
    let version = Number(widget.dataset.version), listVersion = version, busy = false, stopped = false;
    let timer, controller, failures = 0, pendingRefresh = false;
    const mutations = [];
    function error(message) {
        document.querySelectorAll('[data-notification-error]').forEach(node => { node.textContent = message; });
    }
    function close() { panel.hidden = true; toggle.setAttribute('aria-expanded', 'false'); }
    function clear() {
        document.dispatchEvent(new CustomEvent('aura:notifications-cleared'));
        stopped = true; clearTimeout(timer); controller?.abort(); close();
        widget.querySelector('[data-notification-count]').hidden = true;
        widget.querySelector('[data-notification-recent]').replaceChildren();
        center?.querySelector('[data-notification-list]')?.replaceChildren();
    }
    async function request(url, method = 'GET') {
        const response = await fetch(url, {method, credentials: 'same-origin', cache: 'no-store',
            signal: controller.signal, headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrf}});
        if ([401, 403, 419].includes(response.status) || response.redirected) { clear(); throw new Error('session'); }
        if (!response.ok) throw new Error('request');
        return response.json();
    }
    function apply(state) {
        if (state.viewer_key !== widget.dataset.viewer) { clear(); location.reload(); return false; }
        if (state.state_version < version) return false;
        version = state.state_version;
        document.dispatchEvent(new CustomEvent('aura:notification-state', {detail: state}));
        const badge = widget.querySelector('[data-notification-count]');
        badge.textContent = String(state.unread_count);
        badge.hidden = state.unread_count === 0;
        widget.querySelector('[data-notification-read-all]').disabled = state.unread_count === 0;
        const recent = widget.querySelector('[data-notification-recent]');
        recent.replaceChildren();
        if (!state.recent.length) { const empty = document.createElement('p'); empty.textContent = 'Nu ai notificări.'; recent.append(empty); }
        for (const item of state.recent) {
            const article = document.createElement('article'); article.className = 'aura-notification-item' + (item.read_at ? '' : ' is-unread');
            const title = document.createElement('strong'); title.textContent = item.title;
            const body = document.createElement('p'); body.textContent = item.body;
            const date = document.createElement('time'); date.dateTime = item.created_at;
            date.textContent = new Intl.DateTimeFormat('ro-RO', {dateStyle:'short', timeStyle:'short', timeZone:'Europe/Bucharest'}).format(new Date(item.created_at));
            const actions = document.createElement('div'); actions.className = 'aura-notification-actions';
            if (item.open_url) { const link = document.createElement('a'); link.href = item.open_url; link.textContent = 'Deschide'; actions.append(link); }
            if (!item.read_at) {
                const form = document.createElement('form'); form.method = 'POST'; form.action = item.read_url; form.dataset.notificationRead = '';
                const button = document.createElement('button'); button.type = 'submit'; button.textContent = 'Marchează citită'; form.append(button); actions.append(form);
            }
            article.append(title, body, date, actions); recent.append(article);
        }
        return true;
    }
    function schedule() {
        clearTimeout(timer);
        if (!stopped && !document.hidden) timer = setTimeout(() => refresh(), Math.min(300000, interval * (2 ** failures)));
    }
    async function refresh(mutation = null) {
        if (stopped || document.hidden && !mutation) return;
        if (busy) {
            if (mutation && !mutations.includes(mutation)) mutations.push(mutation);
            if (!mutation) pendingRefresh = true;
            return;
        }
        busy = true; controller = new AbortController(); clearTimeout(timer);
        try {
            const state = await request(mutation || widget.dataset.stateUrl, mutation ? 'PATCH' : 'GET');
            if (apply(state) && center && (listVersion !== version || mutation)) {
                const response = await request(center.dataset.listUrl);
                // Only server-rendered, Blade-escaped markup is inserted here.
                center.querySelector('[data-notification-list]').innerHTML = response.html;
                listVersion = version;
            }
            if (!stopped) error('');
            failures = 0;
            if (mutation) channel?.postMessage('invalidate');
        } catch (failure) {
            if (failure.name !== 'AbortError') {
                failures = Math.min(3, failures + 1);
                error(stopped ? 'Sesiunea s-a schimbat. Reautentifică-te pentru notificări.' : 'Notificările nu au putut fi actualizate. Reîncearcă atunci când revine conexiunea.');
            }
        } finally {
            busy = false; schedule();
            if (mutations.length && !stopped) refresh(mutations.shift());
            else if (pendingRefresh && !stopped) { pendingRefresh = false; refresh(); }
        }
    }
    toggle.addEventListener('click', () => {
        const opening = panel.hidden; panel.hidden = !opening; toggle.setAttribute('aria-expanded', String(opening));
        if (opening) refresh();
    });
    widget.querySelector('[data-notification-close]').addEventListener('click', () => { close(); toggle.focus(); });
    document.addEventListener('click', event => { if (!widget.contains(event.target)) close(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') { close(); toggle.focus(); } });
    document.addEventListener('submit', event => {
        if (!event.target.matches('[data-notification-read]')) return;
        event.preventDefault();
        refresh(event.target.action);
    });
    document.addEventListener('visibilitychange', () => { clearTimeout(timer); if (!document.hidden) refresh(); });
    window.addEventListener('online', () => refresh());
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
    window.addEventListener('pagehide', () => { clearTimeout(timer); controller?.abort(); });
    window.addEventListener('storage', event => { if (event.key === 'aura-logged-out' && event.newValue === '1') clear(); });
    document.addEventListener('submit', event => { if (new URL(event.target.action, location.href).pathname === '/logout') clear(); });
    if (channel) channel.onmessage = () => refresh();
    refresh();
})();
