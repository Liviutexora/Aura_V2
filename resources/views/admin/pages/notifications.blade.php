@extends('admin.layouts.app')
@section('content')
<div class="admin-heading"><div><h1>Notificări</h1><p>Campanii interne și starea reală a înregistrării în inbox.</p></div><a class="btn admin-btn" href="{{ route('aura.admin.notifications.create') }}"><x-aura-admin::icon name="plus" /> Creează notificare</a></div>
<div class="tabs"><a class="active" href="{{ route('aura.admin.notifications') }}">Notificări</a><a href="{{ route('aura.admin.announcements') }}">Anunțuri · DEMO</a><a href="{{ route('aura.admin.messageTemplates') }}">Șabloane · DEMO</a><a href="{{ route('aura.admin.delivery-log') }}">Jurnal intern</a></div>
<x-aura-admin::card class="admin-card">
    <div class="table-wrap"><table class="admin-table"><thead><tr><th>Titlu</th><th>Inițiată de</th><th>Confirmată la</th><th>Destinatari</th><th>Citite / necitite</th><th>Rezultat</th></tr></thead><tbody>
    @forelse($campaigns as $campaign)
        <tr><td><a href="{{ route('aura.admin.notifications.show', $campaign) }}">{{ $campaign->title }}</a></td><td>{{ $campaign->creator->name }}</td><td>{{ $campaign->published_at?->timezone('Europe/Bucharest')->format('d.m.Y H:i') ?? 'Neconfirmată' }}</td><td>{{ $campaign->recipient_count }}</td><td>{{ $campaign->read_count }} / {{ $campaign->unread_count }}</td><td>{{ $campaign->status }} · {{ $campaign->recorded_count }} înregistrate · {{ $campaign->skipped_count }} omise · {{ $campaign->failed_count }} eșuate</td></tr>
    @empty<tr><td colspan="6">Nu există campanii. Creează o notificare și verifică destinatarii înainte de confirmare.</td></tr>@endforelse
    </tbody></table></div>
    <div class="pagination">@if($campaigns->previousPageUrl())<a href="{{ $campaigns->previousPageUrl() }}">‹ Înapoi</a>@endif<span>Pagina {{ $campaigns->currentPage() }} / {{ $campaigns->lastPage() }}</span>@if($campaigns->nextPageUrl())<a href="{{ $campaigns->nextPageUrl() }}">Înainte ›</a>@endif</div>
</x-aura-admin::card>
@endsection
