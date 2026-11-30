@extends('admin.layouts.app')
@section('content')
<div class="admin-heading"><div><h1>{{ $assign ? 'Atribuie rolul ADMIN' : 'Revocă rolul ADMIN' }}</h1><p>Verifică identitatea contului înainte de confirmare.</p></div></div>
<x-aura-admin::card class="admin-card">
    <h2>{{ $target->name }}</h2><p>{{ $target->email }}</p>
    <p>{{ $assign ? 'Contul va primi rolul ADMIN și acces la panoul minimal, fără module sensibile.' : 'Contul va reveni la rolul USER și va pierde accesul administrativ.' }}</p>
    <p>Sesiunile existente și asocierile Web Push vor fi revocate. Parola contului rămâne neschimbată.</p>
    @if($errors->any())<div class="admin-notice error-state" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route($assign ? 'aura.admin.admin-roles.store' : 'aura.admin.admin-roles.destroy', $target) }}">
        @csrf
        @unless($assign) @method('DELETE') @endunless
        <label for="role-password">Parola SUPER ADMIN</label>
        <input id="role-password" name="current_password" type="password" required autocomplete="current-password">
        <label><input type="checkbox" name="confirmed" value="1" required> Confirm schimbarea rolului pentru {{ $target->email }}.</label>
        <div class="form-actions"><button class="btn admin-btn" type="submit">{{ $assign ? 'Confirmă atribuirea ADMIN' : 'Confirmă revocarea ADMIN' }}</button><a class="btn admin-btn secondary" href="{{ route('aura.admin.users') }}">Anulează</a></div>
    </form>
</x-aura-admin::card>
@endsection
