@extends('admin.layouts.app')
@section('content')
<div class="admin-heading"><div><h1>Bun venit, {{ auth()->user()->name }}</h1><p>Panoul tău administrativ AURA.</p></div></div>
<x-aura-admin::card class="admin-card">
    <h2>{{ auth()->user()->name }}</h2>
    <p>{{ auth()->user()->email }}</p>
    <p>Rol: {{ auth()->user()->isSuperAdmin() ? 'SUPER ADMIN' : 'Admin' }}</p>
    <p>Responsabilitățile administrative vor fi configurate ulterior. Momentan nu ai module administrative delegate.</p>
    @if(auth()->user()->isSuperAdmin())<a class="btn admin-btn" href="{{ route('aura.admin.dashboard') }}">Dashboard SUPER ADMIN</a>@endif
</x-aura-admin::card>
@endsection
