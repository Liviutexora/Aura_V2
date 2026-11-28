@forelse($notifications as $notification)
    <article class="aura-notification-item {{ $notification->read_at ? '' : 'is-unread' }}">
        <div class="section-head"><h2>{{ $notification->data['title'] }}</h2><small>{{ $notification->read_at ? 'Citită' : 'Necitită' }}</small></div>
        <p>{{ $notification->data['body'] }}</p>
        <time datetime="{{ $notification->created_at->toIso8601String() }}">{{ $notification->created_at->timezone('Europe/Bucharest')->format('d.m.Y H:i') }}</time>
        <div class="aura-notification-actions">
            @if($notification->data['target_type'] ?? null)<a href="{{ route('aura.notifications.open', $notification->id) }}">Deschide pagina</a>@endif
            @unless($notification->read_at)
                <form method="POST" action="{{ route('aura.notifications.read', $notification->id) }}" data-notification-read>@csrf @method('PATCH')<button class="btn secondary" type="submit">Marchează citită</button></form>
            @endunless
        </div>
    </article>
@empty
    <div class="empty-state"><h2>Nu ai notificări{{ request('filter') === 'unread' ? ' necitite' : '' }}.</h2><p>Actualizările noi vor apărea aici.</p></div>
@endforelse
<nav class="aura-notification-pagination" aria-label="Paginare notificări">
    @if($notifications->previousPageUrl())<a href="{{ $notifications->previousPageUrl() }}">‹ Înapoi</a>@endif
    <span>Pagina {{ $notifications->currentPage() }} / {{ $notifications->lastPage() }} · {{ $notifications->total() }} notificări</span>
    @if($notifications->nextPageUrl())<a href="{{ $notifications->nextPageUrl() }}">Înainte ›</a>@endif
</nav>