@extends('admin.layouts.app')
@section('content')
<div class="admin-heading"><div><h1>Adaugă admin</h1><p>Selectează un cont USER activ, cu email verificat. Rolul ADMIN nu primește automat drepturile SUPER ADMIN.</p></div></div>
<x-aura-admin::card class="admin-card">
    <form class="toolbar" method="GET" action="{{ route('aura.admin.admin-roles') }}">
        <input name="q" value="{{ $search }}" placeholder="Nume sau email" aria-label="Caută utilizator" maxlength="255">
        <button class="btn admin-btn" type="submit">Caută</button>
    </form>
    <div class="table-wrap"><table class="admin-table"><thead><tr><th>Nume</th><th>Email</th><th>Acțiune</th></tr></thead><tbody>
    @forelse($users as $user)
        <tr><td>{{ $user->name }}</td><td>{{ $user->email }}</td><td><a class="btn admin-btn secondary" href="{{ route('aura.admin.admin-roles.edit', $user) }}">Selectează</a></td></tr>
    @empty
        <tr><td colspan="3">Niciun cont eligibil găsit.</td></tr>
    @endforelse
    </tbody></table></div>
    {{ $users->links() }}
    <a class="btn admin-btn secondary" href="{{ route('aura.admin.users') }}">Înapoi la utilizatori</a>
</x-aura-admin::card>
@endsection
