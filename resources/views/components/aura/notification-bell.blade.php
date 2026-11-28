@props(['state'])
<div class="aura-notifications" data-notification-widget data-state-url="{{ route('aura.notifications.count') }}" data-viewer="{{ $state['viewer_key'] }}" data-version="{{ $state['state_version'] }}" data-poll-seconds="{{ config('notifications.poll_seconds') }}">
    <button type="button" class="aura-notification-toggle" aria-label="Notificări" aria-expanded="false" aria-controls="notification-panel" data-notification-toggle>
        <svg class="aura-svg aura-svg-bell" aria-hidden="true"><use href="{{ asset('assets/aura/icons.svg') }}#bell"></use></svg>
        <span class="aura-notification-count" data-notification-count @if($state['unread_count'] === 0) hidden @endif>{{ $state['unread_count'] }}</span>
    </button>
    <section class="aura-notification-panel" id="notification-panel" aria-label="Notificări recente" hidden>
        <div class="section-head"><h2>Notificări</h2><button type="button" data-notification-close aria-label="Închide notificările">✕</button></div>
        <p data-notification-error role="status"></p>
        <div data-notification-recent>
            @forelse($state['recent'] as $notification)
                <article class="aura-notification-item {{ $notification['read_at'] ? '' : 'is-unread' }}">
                    <strong>{{ $notification['title'] }}</strong><p>{{ $notification['body'] }}</p>
                    <time datetime="{{ $notification['created_at'] }}">{{ \Carbon\CarbonImmutable::parse($notification['created_at'])->timezone('Europe/Bucharest')->format('d.m.Y H:i') }}</time>
                    <div class="aura-notification-actions">
                        @if($notification['open_url'])<a href="{{ $notification['open_url'] }}">Deschide</a>@endif
                        @unless($notification['read_at'])<form method="POST" action="{{ $notification['read_url'] }}" data-notification-read>@csrf @method('PATCH')<button type="submit">Marchează citită</button></form>@endunless
                    </div>
                </article>
            @empty
                <p>Nu ai notificări.</p>
            @endforelse
        </div>
        <form method="POST" action="{{ route('aura.notifications.read-all') }}" data-notification-read>@csrf @method('PATCH')<button type="submit" data-notification-read-all @disabled($state['unread_count'] === 0)>Marchează toate ca citite</button></form>
        <a class="btn secondary" href="{{ route('aura.notifications') }}">Toate notificările</a>
    </section>
</div>