(() => {
    'use strict';
    const config = window.AURA_PUSH;
    if (!config || !('serviceWorker' in navigator)) return;
    const section = document.querySelector('[data-push-settings]');
    const status = section?.querySelector('[data-push-status]');
    const enable = section?.querySelector('[data-push-enable]');
    const disable = section?.querySelector('[data-push-disable]');
    const reset = section?.querySelector('[data-push-reset]');
    const globalToggle = section?.querySelector('[data-push-global]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    let registration, pending, current, binding, lastState, challengeTimer, busy = false, stopped = false;
    const receivedChallenges = new Map();
    const say = text => { if (status) status.textContent = text; };
    const messageWorker = message => registration?.active?.postMessage(message);
    async function api(url, method = 'GET', data = undefined) {
        const response = await fetch(url, {method, credentials:'same-origin', cache:'no-store',
            headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':csrf},
            body:data === undefined ? undefined : JSON.stringify(data)});
        if (!response.ok) {
            const failure = await response.json().catch(() => ({}));
            const error = new Error(failure.message || 'Operațiunea nu a reușit. Încearcă din nou.');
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
        stopped = true; binding = null; pending = null; clearTimeout(challengeTimer); receivedChallenges.clear(); badge(0);
        messageWorker({type:'AURA_PUSH_CLEAR'});
    }
    function syncBadge(state) {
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
            channel.port1.onmessage = event => { clearTimeout(timer); channel.port1.close(); resolve(event.data?.version === 1 && event.data?.enabled === true); };
            registration.active.postMessage({type:'AURA_PUSH_CAPABILITIES'}, [channel.port2]);
        });
    }
    async function refresh() {
        if (busy || stopped || document.hidden) return;
        busy = true;
        try {
            const ready = config.enabled && await capabilities();
            if (ready && section) await api(config.publicKeyUrl);
            const summary = await api(config.devicesUrl);
            const local = await registration?.pushManager.getSubscription();
            const endpointHash = local ? await hash(local.endpoint) : null;
            current = summary.devices.find(device => device.endpoint_hash === endpointHash);
            binding = current?.status === 'active' ? current.binding_id : null;
            if (binding) messageWorker({type:'AURA_PUSH_BIND', binding_id:binding});
            else if (!pending) messageWorker({type:'AURA_PUSH_CLEAR'});
            if (lastState) syncBadge(lastState);
            if (!section) return;
            globalToggle.checked = summary.push_enabled;
            globalToggle.disabled = !config.enabled;
            const supported = window.isSecureContext && 'PushManager' in window && 'Notification' in window;
            const ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1;
            const standalone = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
            const permitted = supported && Notification.permission !== 'denied' && (!ios || standalone);
            enable.disabled = !ready || !permitted;
            enable.hidden = Boolean(binding);
            disable.hidden = !current || !['active','pending','reauthorization_required'].includes(current.status);
            if (!config.enabled) say('Web Push este dezactivat pentru acest mediu.');
            else if (!supported) say('Browserul nu oferă Web Push în acest context. Folosește un browser compatibil și o conexiune securizată.');
            else if (ios && !standalone) say('Adaugă AURA pe ecranul principal și deschide aplicația de acolo pentru activare.');
            else if (Notification.permission === 'denied') say('Permisiunea este refuzată. Permite notificările în setările browserului sau ale sistemului.');
            else if (!ready) say('Este necesară versiunea nouă a Service Worker-ului. Acceptă actualizarea PWA oferită și redeschide Setări.');
            else if (binding) say('Notificările sunt activate pe acest dispozitiv.' + (summary.push_enabled ? '' : ' Trimiterea este suspendată pentru cont.'));
            else say('Activează notificările pentru a confirma acest dispozitiv. Confirmarea poate dura până la următoarea rulare a schedulerului.');
            const devices = section.querySelector('[data-push-devices]');
            devices.replaceChildren();
            const labels = {active:'Activ', pending:'Așteaptă confirmarea', revoked:'Revocat', expired:'Expirat / invalid', reauthorization_required:'Necesită reactivare'};
            for (const device of summary.devices) {
                const row = document.createElement('p');
                const text = document.createElement('span');
                text.textContent = (device.id === current?.id ? 'Acest dispozitiv' : 'Dispozitiv AURA') + ' · ' + (labels[device.status] || 'Indisponibil') + ' · ' + new Date(device.last_seen_at).toLocaleDateString('ro-RO');
                row.append(text);
                if (['active','pending','reauthorization_required'].includes(device.status)) {
                    const button = document.createElement('button'); button.type = 'button'; button.className = 'btn secondary'; button.textContent = 'Revocă';
                    button.onclick = () => revoke(device.id, device.id === current?.id); row.append(button);
                }
                devices.append(row);
            }
            if (!summary.devices.length) devices.textContent = 'Nu există dispozitive înregistrate.';
        } catch (failure) { say(failure.message); }
        finally { busy = false; }
    }
    async function confirmChallenge(data) {
        if (!pending || pending.id !== data.subscription_id || pending.binding_id !== data.binding_id) return;
        const id = pending.id;
        try {
            await api(config.storeUrl + '/' + id + '/confirm', 'POST', {challenge:data.challenge});
            pending = null; clearTimeout(challengeTimer); receivedChallenges.clear(); binding = data.binding_id;
            say('Dispozitivul a fost confirmat. Notificările sunt activate.');
            await refresh();
        } catch (failure) { pending = null; clearTimeout(challengeTimer); enable.disabled = false; say(failure.message); messageWorker({type:'AURA_PUSH_CLEAR'}); }
    }
    navigator.serviceWorker.addEventListener('message', event => {
        if (stopped || !event.source?.scriptURL) return;
        const source = new URL(event.source.scriptURL);
        if (source.origin !== location.origin || source.pathname !== '/sw.js' || event.data?.type !== 'AURA_PUSH_CHALLENGE') return;
        receivedChallenges.set(event.data.binding_id, event.data);
        confirmChallenge(event.data);
    });
    enable?.addEventListener('click', async () => {
        if (busy || stopped) return;
        // Invoked synchronously from the user's click for iOS permission requirements.
        const permission = Notification.requestPermission();
        busy = true; enable.disabled = true;
        try {
            if (await permission !== 'granted') { say('Permisiunea nu a fost acordată. Inboxul AURA rămâne disponibil.'); return; }
            const key = await api(config.publicKeyUrl);
            let local = await registration.pushManager.getSubscription();
            if (local && local.options.applicationServerKey && String(new Uint8Array(local.options.applicationServerKey)) !== String(bytes(key.public_key))) {
                if (current) await api(config.storeUrl + '/' + current.id, 'DELETE');
                await local.unsubscribe(); local = null;
            }
            local ||= await registration.pushManager.subscribe({userVisibleOnly:true, applicationServerKey:bytes(key.public_key)});
            pending = await api(config.storeUrl, 'POST', local.toJSON());
            binding = pending.binding_id;
            messageWorker({type:'AURA_PUSH_BIND', binding_id:binding});
            if (pending.status === 'active') { pending = null; say('Notificările sunt activate pe acest dispozitiv.'); }
            else {
                say('Așteaptă notificarea de confirmare pe acest dispozitiv. Păstrează pagina deschisă.');
                clearTimeout(challengeTimer);
                challengeTimer = setTimeout(() => {
                    pending = null; enable.disabled = false;
                    say('Confirmarea a expirat. Activează din nou notificările și verifică schedulerul și workerul Push.');
                }, Math.max(1000, new Date(pending.challenge_expires_at).getTime() - Date.now()));
                const early = receivedChallenges.get(binding);
                if (early) setTimeout(() => confirmChallenge(early), 0);
            }
        } catch (failure) { pending = null; say(failure.message); if (failure.status === 409) reset.hidden = false; }
        finally { busy = false; enable.disabled = Boolean(pending); }
    });
    async function revoke(id, localDevice) {
        try {
            await api(config.storeUrl + '/' + id, 'DELETE');
            if (localDevice) { await (await registration?.pushManager.getSubscription())?.unsubscribe(); binding = null; messageWorker({type:'AURA_PUSH_CLEAR'}); badge(0); }
            await refresh();
        } catch (failure) { say(failure.message); }
    }
    disable?.addEventListener('click', () => { if (current) revoke(current.id, true); });
    reset?.addEventListener('click', async () => {
        try {
            const local = await registration?.pushManager.getSubscription();
            if (local) await local.unsubscribe();
            binding = null; pending = null; clearTimeout(challengeTimer); messageWorker({type:'AURA_PUSH_CLEAR'});
            reset.hidden = true; await refresh(); say('Abonarea locală a fost eliminată. Activează din nou notificările.');
        } catch (failure) { say(failure.message); }
    });
    globalToggle?.addEventListener('change', async () => {
        try { await api(config.preferencesUrl, 'PATCH', {push_enabled:globalToggle.checked}); await refresh(); }
        catch (failure) { say(failure.message); }
    });
    document.addEventListener('aura:notification-state', event => syncBadge(event.detail));
    document.addEventListener('aura:notifications-cleared', clear);
    document.addEventListener('submit', event => {
        if (new URL(event.target.action, location.href).pathname !== '/logout') return;
        clear(); registration?.pushManager.getSubscription().then(local => local?.unsubscribe()).catch(() => {});
    });
    window.addEventListener('storage', event => { if (event.key === 'aura-logged-out' && event.newValue === '1') clear(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden && section && !pending) refresh(); });
    navigator.serviceWorker.addEventListener('controllerchange', () => refresh());
    refresh();
})();
