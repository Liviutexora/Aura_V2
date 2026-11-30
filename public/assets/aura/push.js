(() => {
    'use strict';
    const config = window.AURA_PUSH;
    if (!config || !('serviceWorker' in navigator)) return;
    const section = document.querySelector('[data-push-settings]');
    const status = section?.querySelector('[data-push-status]');
    const progress = section?.querySelector('[data-push-progress]');
    const help = section?.querySelector('[data-push-help]');
    const enable = section?.querySelector('[data-push-enable]');
    const disable = section?.querySelector('[data-push-disable]');
    const reset = section?.querySelector('[data-push-reset]');
    const globalToggle = section?.querySelector('[data-push-global]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    let registration, pending, current, binding, lastState, pollTimer;
    let busy = false, stopped = false, available = false, configured = false, activationFailed = false, refreshRequested = false;
    const messageWorker = message => registration?.active?.postMessage(message);
    function display(state, hint = '') {
        if (!section) return;
        section.dataset.state = state;
        section.setAttribute('aria-busy', String(state === 'pending'));
        status.textContent = {disabled:'Notificări dezactivate', pending:'Se activează notificările...',
            active:'Notificări activate', failed:'Activarea notificărilor nu a reușit.'}[state];
        progress.hidden = state !== 'pending';
        help.textContent = hint;
        enable.textContent = state === 'failed' ? 'Încearcă din nou' : 'Activează notificările';
        enable.hidden = state === 'active' || state === 'pending';
        enable.disabled = busy || !available;
    }
    async function api(url, method = 'GET', data = undefined) {
        const response = await fetch(url, {method, credentials:'same-origin', cache:'no-store', redirect:'error',
            headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':csrf},
            body:data === undefined ? undefined : JSON.stringify(data)});
        if (!response.ok) {
            const error = new Error('push_request_failed');
            error.status = response.status;
            throw error;
        }
        return response.json();
    }
    function badge(count) {
        try {
            if (!config.enabled || count === 0) navigator.clearAppBadge?.().catch(() => {});
            else navigator.setAppBadge?.(count).catch(() => {});
        } catch {}
    }
    function clear() {
        stopped = true; binding = null; pending = null; clearTimeout(pollTimer); badge(0);
        messageWorker({type:'AURA_PUSH_CLEAR'});
    }
    function syncBadge(state) {
        if (stopped) return;
        lastState = state;
        badge(state.unread_count);
        if (binding) messageWorker({type:'AURA_PUSH_STATE', binding_id:binding,
            state_version:state.state_version, unread_count:state.unread_count});
    }
    function bytes(value) {
        const raw = atob(value.replace(/-/g,'+').replace(/_/g,'/') + '='.repeat((4-value.length%4)%4));
        return Uint8Array.from(raw, c => c.charCodeAt(0));
    }
    async function hash(value) {
        const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(value));
        return [...new Uint8Array(digest)].map(byte => byte.toString(16).padStart(2,'0')).join('');
    }
    async function capabilities() {
        registration = await navigator.serviceWorker.getRegistration('/');
        if (!registration?.active) return false;
        return new Promise(resolve => {
            const channel = new MessageChannel();
            const timer = setTimeout(() => { channel.port1.close(); resolve(false); }, 2000);
            channel.port1.onmessage = event => { clearTimeout(timer); channel.port1.close(); resolve(event.data?.version >= 2 && event.data?.enabled === true); };
            registration.active.postMessage({type:'AURA_PUSH_CAPABILITIES'}, [channel.port2]);
        });
    }
    function schedulePoll() {
        clearTimeout(pollTimer);
        if (!section || stopped || document.hidden || !pending) return;
        const remaining = new Date(pending.challenge_expires_at).getTime() - Date.now();
        if (!Number.isFinite(remaining) || remaining <= 0) {
            pending = null; activationFailed = true; display('failed');
            return;
        }
        pollTimer = setTimeout(refresh, Math.min(4000, remaining));
    }
    function renderDevices(devices) {
        if (!section) return;
        const list = section.querySelector('[data-push-devices]');
        list.replaceChildren();
        const labels = {active:'Activ', pending:'Activare în curs', revoked:'Revocat', expired:'Necesită reactivare', reauthorization_required:'Necesită reactivare'};
        for (const device of devices) {
            const row = document.createElement('p');
            const text = document.createElement('span');
            text.textContent = (device.id === current?.id ? 'Acest dispozitiv' : 'Dispozitiv AURA') + ' · ' + (labels[device.status] || 'Indisponibil') + ' · ' + new Date(device.last_seen_at).toLocaleDateString('ro-RO');
            row.append(text);
            if (['active','pending','reauthorization_required'].includes(device.status)) {
                const button = document.createElement('button'); button.type = 'button'; button.className = 'btn secondary'; button.textContent = 'Revocă';
                button.onclick = () => revoke(device.id, device.id === current?.id); row.append(button);
            }
            list.append(row);
        }
        if (!devices.length) list.textContent = 'Nu există dispozitive înregistrate.';
    }
    async function refresh() {
        if (stopped || document.hidden) return;
        if (busy) { refreshRequested = true; return; }
        clearTimeout(pollTimer);
        busy = true;
        try {
            const ready = config.enabled && await capabilities();
            if (ready && section && !configured) { await api(config.publicKeyUrl); configured = true; }
            const summary = await api(config.devicesUrl);
            const local = await registration?.pushManager?.getSubscription();
            const endpointHash = local ? await hash(local.endpoint) : null;
            if (stopped) return;
            current = summary.devices.find(device => device.endpoint_hash === endpointHash);
            binding = current?.binding_id || null;
            pending = config.enabled && current?.status === 'pending' && binding ? current : null;
            if (binding) messageWorker({type:'AURA_PUSH_BIND', binding_id:binding});
            else messageWorker({type:'AURA_PUSH_CLEAR'});
            if (lastState) syncBadge(lastState);
            if (!section) return;
            globalToggle.checked = summary.push_enabled;
            globalToggle.disabled = !config.enabled;
            const supported = window.isSecureContext && 'PushManager' in window && 'Notification' in window;
            const ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1;
            const standalone = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
            available = ready && supported && Notification.permission !== 'denied' && (!ios || standalone);
            let hint = '';
            if (!config.enabled) hint = 'Notificările pe dispozitiv nu sunt disponibile momentan.';
            else if (!supported) hint = 'Folosește un browser compatibil și o conexiune securizată.';
            else if (ios && !standalone) hint = 'Adaugă AURA pe ecranul principal și deschide aplicația de acolo pentru activare.';
            else if (Notification.permission === 'denied') hint = 'Permite notificările în setările browserului sau ale sistemului.';
            else if (!ready) hint = 'Acceptă actualizarea AURA oferită și redeschide Setări.';
            if (!config.enabled) {
                display('disabled', hint);
            } else if (current?.status === 'active' && binding) {
                activationFailed = false;
                if (!summary.push_enabled) hint = 'Trimiterea este suspendată pentru cont.';
                display('active', hint);
            } else if (pending) {
                activationFailed = false; display('pending', hint);
            } else {
                activationFailed ||= Boolean(current && !['revoked'].includes(current.status));
                display(activationFailed ? 'failed' : 'disabled', hint);
            }
            disable.hidden = !current || !['active','pending','reauthorization_required'].includes(current.status);
            renderDevices(summary.devices);
        } catch (failure) {
            if ([401,403,419].includes(failure.status)) clear();
            activationFailed = true; display('failed');
        } finally {
            busy = false;
            if (enable) enable.disabled = !available;
            if (refreshRequested && !stopped) { refreshRequested = false; refresh(); }
            else schedulePoll();
        }
    }
    navigator.serviceWorker.addEventListener('message', event => {
        if (stopped || !event.source?.scriptURL) return;
        const source = new URL(event.source.scriptURL);
        if (source.origin === location.origin && source.pathname === '/sw.js'
            && ['AURA_PUSH_CONFIRMATION','AURA_PUSH_REACTIVATE'].includes(event.data?.type)) refresh();
    });
    enable?.addEventListener('click', async () => {
        if (busy || stopped || !available) return;
        // Keep the permission request in the explicit click's user gesture.
        const permission = Notification.requestPermission();
        busy = true; activationFailed = false; display('pending');
        try {
            if (await permission !== 'granted') { activationFailed = true; return; }
            const key = await api(config.publicKeyUrl);
            let local = await registration.pushManager.getSubscription();
            if (local && local.options.applicationServerKey && String(new Uint8Array(local.options.applicationServerKey)) !== String(bytes(key.public_key))) {
                if (current) await api(config.storeUrl + '/' + current.id, 'DELETE');
                await local.unsubscribe(); local = null;
            }
            if (stopped) return;
            local ||= await registration.pushManager.subscribe({userVisibleOnly:true, applicationServerKey:bytes(key.public_key)});
            const result = await api(config.storeUrl, 'POST', local.toJSON());
            if (stopped) return;
            pending = result.status === 'pending' ? result : null;
            binding = result.binding_id;
            messageWorker({type:'AURA_PUSH_BIND', binding_id:binding});
        } catch (failure) {
            activationFailed = true;
            if (failure.status === 409) reset.hidden = false;
        } finally {
            busy = false;
            if (!stopped) await refresh();
        }
    });
    async function revoke(id, localDevice) {
        try {
            await api(config.storeUrl + '/' + id, 'DELETE');
            if (localDevice) {
                await (await registration?.pushManager?.getSubscription())?.unsubscribe();
                binding = null; pending = null; activationFailed = false;
                clearTimeout(pollTimer); messageWorker({type:'AURA_PUSH_CLEAR'}); badge(0);
            }
            await refresh();
        } catch { if (help) help.textContent = 'Modificarea nu a putut fi salvată. Încearcă din nou.'; }
    }
    disable?.addEventListener('click', () => { if (current) revoke(current.id, true); });
    reset?.addEventListener('click', async () => {
        try {
            await (await registration?.pushManager?.getSubscription())?.unsubscribe();
            binding = null; pending = null; activationFailed = false; clearTimeout(pollTimer);
            messageWorker({type:'AURA_PUSH_CLEAR'}); reset.hidden = true; await refresh();
        } catch { display('failed'); }
    });
    globalToggle?.addEventListener('change', async () => {
        try { await api(config.preferencesUrl, 'PATCH', {push_enabled:globalToggle.checked}); await refresh(); }
        catch { if (help) help.textContent = 'Modificarea nu a putut fi salvată. Încearcă din nou.'; }
    });
    document.addEventListener('aura:notification-state', event => syncBadge(event.detail));
    document.addEventListener('aura:notifications-cleared', clear);
    document.addEventListener('submit', event => {
        if (new URL(event.target.action, location.href).pathname !== '/logout') return;
        clear(); registration?.pushManager?.getSubscription().then(local => local?.unsubscribe()).catch(() => {});
    });
    window.addEventListener('storage', event => { if (event.key === 'aura-logged-out' && event.newValue === '1') clear(); });
    document.addEventListener('visibilitychange', () => {
        clearTimeout(pollTimer);
        if (!document.hidden) refresh();
    });
    window.addEventListener('focus', () => refresh());
    navigator.serviceWorker.addEventListener('controllerchange', () => refresh());
    refresh();
})();
