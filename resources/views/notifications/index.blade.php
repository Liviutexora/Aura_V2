@extends('layouts.project')
@section('title', 'Notificările tale — Aura')
@section('project-content')
<div class="heading"><div><div class="eyebrow">CONTUL TĂU AURA</div><h1>Notificările tale</h1><p>Actualizări despre activitatea ta și mesaje din AURA.</p></div></div>
<section class="card aura-notification-center" data-notification-center data-list-url="{{ request()->fullUrl() }}">
    <nav class="tabs" aria-label="Filtre notificări">
        <a href="{{ route('aura.notifications') }}" @if($filter === 'all') aria-current="page" class="active" @endif>Toate</a>
        <a href="{{ route('aura.notifications', ['filter' => 'unread']) }}" @if($filter === 'unread') aria-current="page" class="active" @endif>Necitite</a>
    </nav>
    <form method="POST" action="{{ route('aura.notifications.read-all') }}" data-notification-read>@csrf @method('PATCH')<button class="btn secondary" type="submit">Marchează toate ca citite</button></form>
    <p data-notification-error role="status"></p>
    <div data-notification-list>@include('notifications.list')</div>
</section>
@endsection