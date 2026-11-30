@extends('layouts.app')
@section('body')
@php($showPreferences = request()->query('section') === 'preferences')
<x-aura.user-header /><main class="wrap"><nav class="subnav" aria-label="Navigare utilizator"><a href="{{ route('aura.dashboard') }}" class="">Dashboard</a><a href="{{ route('aura.opportunities') }}" class="">Oportunități</a><a href="{{ route('aura.missions') }}" class="">Misiunile mele</a><a href="{{ route('aura.projects') }}" class="">Proiectele mele</a><a href="{{ route('aura.achievements') }}" class="">Realizări</a><a href="{{ route('aura.wallet') }}" class="">Wallet</a><a href="{{ route('aura.referrals') }}" class="">Recomandări</a><a href="{{ route('aura.resources') }}" class="{{ request()->routeIs('aura.resources*') ? 'active' : '' }}">Resurse</a><a href="{{ route('aura.integrations') }}" class="">Aplicațiile mele</a></nav><div class="detail"><div class="heading"><div><div class="eyebrow">SPAȚIUL TĂU DE OPORTUNITĂȚI</div><h1>{{ $showPreferences ? 'Preferințe' : 'Setările contului' }}</h1><p>{{ $showPreferences ? 'Notificările și dispozitivele tale Aura.' : 'Datele tale și securitatea contului Aura.' }}</p></div></div>@unless($showPreferences)<x-aura.pwa-install /><form class="card settings-form" id="profile-form" method="POST" action="{{ route('aura.settings.profile.update') }}">@csrf<h2>Datele contului</h2>@if($errors->has('name') || $errors->has('email') || $errors->has('phone'))
<div class="notice" role="alert" style="color:#ff9fb1">
    @foreach(array_merge($errors->get('name'), $errors->get('email'), $errors->get('phone')) as $message)
        {{ $message }}<br>
    @endforeach
</div>
@elseif(session('profile_status'))
<div class="notice" role="status" style="color:#9cf3a8">{{ session('profile_status') }}</div>
@endif
<label for="profile-name">Nume complet</label>
<input id="profile-name" name="name" value="{{ old('name', auth()->user()->name) }}" required autocomplete="name">
@error('name', 'profileUpdate')
<small role="alert" style="display:block;color:#ff9fb1;margin-top:6px">{{ $message }}</small>
@enderror
<label for="profile-email">Email</label>
<input id="profile-email" name="email" type="email" value="{{ old('email', auth()->user()->email) }}" required autocomplete="email">
<small>Stare email: {{ auth()->user()->hasVerifiedEmail() ? 'Verificat' : 'Neverificat' }}</small>
@error('email', 'profileUpdate')
<small role="alert" style="display:block;color:#ff9fb1;margin-top:6px">{{ $message }}</small>
@enderror
<label for="profile-phone">Telefon</label>
<input id="profile-phone" name="phone" type="tel" value="{{ old('phone', auth()->user()->phone ?? '') }}" autocomplete="tel">
@error('phone', 'profileUpdate')
<small role="alert" style="display:block;color:#ff9fb1;margin-top:6px">{{ $message }}</small>
@enderror
<label for="profile-locale">Limba interfeței</label><select id="profile-locale" name="locale"><option value="ro">Română</option></select>
@error('locale', 'profileUpdate')
<small role="alert" style="display:block;color:#ff9fb1;margin-top:6px">{{ $message }}</small>
@enderror
<button class="btn" type="submit" data-profile-save style="margin-top:20px">Salvează modificările</button></form>
<template id="profile-email-confirmation-template" data-current-email="{{ auth()->user()->email }}" data-reopen="{{ $errors->profileUpdate->has('current_password') ? '1' : '0' }}">
<button class="dialog-close" type="button" data-profile-email-cancel aria-label="Închide dialogul">✕</button>
<h2>Confirmă identitatea</h2>
<p>Pentru a modifica adresa de email, introdu parola curentă a contului tău.</p>
<label for="profile-email-current-password">Parola curentă</label>
<input id="profile-email-current-password" name="current_password" type="password" form="profile-form" required autocomplete="off">
@error('current_password', 'profileUpdate')
<small class="dialog-error" role="alert">{{ $message }}</small>
@enderror
<div class="dialog-actions">
<button class="btn" type="button" data-profile-email-confirm>Confirmă schimbarea</button>
<button class="btn secondary" type="button" data-profile-email-cancel>Anulează</button>
</div>
<p class="dialog-helper">Parola este verificată securizat de Laravel și nu este stocată în browser.</p>
</template>
<form class="card settings-form" id="password-form" method="POST" action="{{ route('aura.settings.password.update') }}" style="margin-top:24px">
@csrf
<h2>Schimbă parola</h2>
<label>Parola actuală</label>
<input type="password" name="current_password" required autocomplete="current-password">
@error('current_password')
<small role="alert" style="display:block;color:#ff9fb1;margin-top:6px">{{ $message }}</small>
@enderror
<label>Parola nouă</label>
<input type="password" name="password" minlength="8" required autocomplete="new-password">
@error('password')
<small role="alert" style="display:block;color:#ff9fb1;margin-top:6px">{{ $message }}</small>
@enderror
<label>Confirmă parola nouă</label>
<input type="password" name="password_confirmation" minlength="8" required autocomplete="new-password">
@error('password_confirmation')
<small role="alert" style="display:block;color:#ff9fb1;margin-top:6px">{{ $message }}</small>
@enderror
@if(session('password_status'))
<div role="status" style="color:#9cf3a8;font-size:12px;margin-bottom:14px">Parola a fost schimbată cu succes.</div>
@endif
<button class="btn" style="margin-top:20px">Schimbă parola</button>
</form>
@else
@if(config('notifications.enabled'))
<form class="card settings-form aura-notification-preferences" method="POST" action="{{ route('aura.notifications.preferences') }}">
    @csrf @method('PATCH')
    <h2>Notificări interne</h2>
    @if(session('notification_status'))<p role="status">{{ session('notification_status') }}</p>@endif
    <input type="hidden" name="mission_updates" value="0"><label><input type="checkbox" name="mission_updates" value="1" @checked($notificationPreference->mission_updates)> Actualizări despre proiecte și misiuni</label>
    <input type="hidden" name="announcements" value="0"><label><input type="checkbox" name="announcements" value="1" @checked($notificationPreference->announcements)> Anunțuri AURA</label>
    <p>Informările despre abonament și cont rămân disponibile în inbox.</p>
    <button class="btn" type="submit">Salvează notificările</button>
</form>
<x-aura.push-settings />
@else
<div class="card settings-form">
    <h2>Notificări interne</h2>
    <label><input type="checkbox" checked style="width:auto"> Mementouri despre misiuni (preferință demo)</label><label><input type="checkbox" style="width:auto"> Noutăți și oportunități recomandate (preferință demo)</label>
</div>
@endif
@endif
</div><footer class="footer"><span><svg class="aura-svg aura-svg-crown" aria-hidden="true"><use href="{{ asset('assets/aura/icons.svg') }}#crown"></use></svg> Aura · Descoperă oportunități. Câștigă mai mult.</span><span>Date demonstrative · Câștigurile sunt condiționate și nu sunt garantate.</span></footer></main>
@unless($showPreferences)
<script src="{{ asset('assets/aura/settings-security.js') }}" defer></script>
@endunless
@endsection
