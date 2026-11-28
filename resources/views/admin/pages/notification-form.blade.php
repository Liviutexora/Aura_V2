@extends('admin.layouts.app')
@section('content')
<div class="admin-heading"><div><h1>{{ $campaign ? 'Notificare internă' : 'Creează notificare' }}</h1><p>Salvează ciorna, pregătește destinatarii și confirmă trimiterea după previzualizare.</p></div><a href="{{ route('aura.admin.notifications') }}">Înapoi la notificări</a></div>
@if(!$campaign || in_array($campaign->status, ['draft', 'ready'], true))
<x-aura-admin::card class="admin-card">
    <form method="GET" action="{{ $campaign ? route('aura.admin.notifications.show', $campaign) : route('aura.admin.notifications.create') }}" class="toolbar">
        <label for="recipient-search">Caută destinatari după nume sau email exact</label><input id="recipient-search" name="q" value="{{ $search }}" maxlength="100"><button class="btn admin-btn secondary">Caută</button>
    </form>
    <p class="helper">Caută destinatarii înainte de completare. Sunt afișate maximum 100 de rezultate; căutarea reîncarcă formularul.</p>
    <form class="admin-form" method="POST" action="{{ $campaign ? route('aura.admin.notifications.update', $campaign) : route('aura.admin.notifications.store') }}" data-submit-once>
        @csrf @if($campaign) @method('PATCH') @endif
        <input type="hidden" name="request_key" value="{{ old('request_key', $requestKey) }}">
        <label class="full">Canal<select name="push_requested"><option value="0" @selected(!old('push_requested', $campaign?->push_requested ?? false))>Notificare internă</option><option value="1" @selected(old('push_requested', $campaign?->push_requested ?? false))>Notificare internă + Web Push</option></select></label>
        @if($campaign)<input type="hidden" name="preview_version" value="{{ $campaign->preview_version }}">@endif
        <label class="full">Titlu<input name="title" maxlength="160" required value="{{ old('title', $campaign?->title) }}"></label>
        <label class="full">Mesaj<textarea name="body" maxlength="1000" rows="5" required>{{ old('body', $campaign?->body) }}</textarea></label>
        <label>Tip<select name="category"><option value="system" @selected(old('category', $campaign?->category ?? 'system') === 'system')>Informare de sistem</option><option value="announcement" @selected(old('category', $campaign?->category) === 'announcement')>Anunț opțional</option></select></label>
        <label>Audiență<select name="audience" data-campaign-audience>
            @foreach(['individual' => 'Un utilizator', 'selected' => 'Utilizatori selectați', 'plan' => 'Abonament curent', 'all' => 'Toți utilizatorii eligibili'] as $value => $label)
                <option value="{{ $value }}" @selected(old('audience', $campaign?->audience ?? 'individual') === $value)>{{ $label }}</option>
            @endforeach
        </select></label>
        <label class="full">Utilizatori (Ctrl/Cmd pentru selecție multiplă)<select name="user_ids[]" multiple size="6">
            @foreach($users as $user)<option value="{{ $user->id }}" @selected(in_array($user->id, (array) old('user_ids', $campaign?->selector['user_ids'] ?? [])))>{{ $user->name }} · {{ $user->email }}</option>@endforeach
        </select></label>
        <label>Tip de abonament<select name="plan_id"><option value="">Alege planul pentru audiența „Abonament curent”</option>@foreach($plans as $plan)<option value="{{ $plan->id }}" @selected((string) old('plan_id', $campaign?->selector['plan_id'] ?? '') === (string) $plan->id)>{{ $plan->name }}</option>@endforeach</select></label>
        <label>Link intern opțional<input name="internal_link" maxlength="200" value="{{ old('internal_link', $internalLink) }}" placeholder="/dashboard"></label>
        <p class="helper full">Pagini permise: /dashboard, /projects, /missions, /opportunities, /subscriptions, /settings sau un proiect/misiune numeric. Destinatarul trebuie să poată accesa resursa.</p>
        <div class="full form-actions"><button class="btn admin-btn">Salvează ciorna</button></div>
    </form>
</x-aura-admin::card>
@endif
@if($campaign)
<x-aura-admin::card class="admin-card" style="margin-top:20px">
    <h2>Previzualizare</h2><h3>{{ $campaign->title }}</h3><p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $campaign->body }}</p><p>Tip: {{ $campaign->category }} · Stare: {{ $campaign->status }}</p>
    <p>Canal: {{ $campaign->push_requested ? 'Internă + Web Push, numai pe dispozitivele activate' : 'Internă' }}</p>
    <p><strong>{{ $campaign->recipient_count }} destinatari fixați</strong>. La procesare se verifică din nou contul, abonamentul selectat și preferințele. Anunțurile opționale ajung numai la utilizatorii care le-au activat în Setări.</p>
    @if($campaign->status === 'draft')
        <form method="POST" action="{{ route('aura.admin.notifications.preview', $campaign) }}" data-submit-once>@csrf<button class="btn admin-btn">Pregătește destinatarii</button></form>
    @elseif($campaign->status === 'preparing')
        <p>Pregătire în curs. Schedulerul continuă loturile.</p><a class="btn admin-btn secondary" href="{{ route('aura.admin.notifications.show', $campaign) }}">Actualizează previzualizarea</a>
    @elseif($campaign->status === 'ready')
        <form method="POST" action="{{ route('aura.admin.notifications.publish', $campaign) }}" data-submit-once>@csrf
            <input type="hidden" name="preview_version" value="{{ $campaign->preview_version }}">
            <label><input type="checkbox" name="confirmed" value="1" required> Confirm trimiterea către cei {{ $campaign->recipient_count }} destinatari.</label>
            <button class="btn admin-btn" @disabled($campaign->recipient_count === 0)>Trimite notificarea</button>
        </form>
    @endif
    @unless(in_array($campaign->status, ['cancelled', 'failed'], true))
        <form method="POST" action="{{ route('aura.admin.notifications.cancel', $campaign) }}" style="margin-top:18px" data-submit-once>@csrf<button class="btn admin-btn secondary">Oprește campania</button></form>
    @endunless
</x-aura-admin::card>
@endif
<script src="{{ asset('assets/admin/notifications.js') }}" defer></script>
@endsection
