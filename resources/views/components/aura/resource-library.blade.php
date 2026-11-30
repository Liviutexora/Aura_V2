@props(['documents', 'hasDocuments', 'admin' => false])
@php($indexRoute = $admin ? 'aura.admin.resources' : 'aura.resources')
<style>
.aura-resource-library{margin-top:24px}.aura-resource-filters,.aura-resource-upload{display:flex;flex-wrap:wrap;gap:16px;align-items:end}.aura-resource-filters>div,.aura-resource-upload>div{flex:1 1 180px;min-width:0}.aura-resource-library input,.aura-resource-library select,.aura-resource-upload input{width:100%;box-sizing:border-box}.aura-resource-filters label,.aura-resource-upload label{display:block;margin-bottom:8px}.aura-resource-list{display:grid;gap:16px;margin-top:24px}.aura-resource-row{display:flex;align-items:center;justify-content:space-between;gap:20px}.aura-resource-info{min-width:0}.aura-resource-info h2{margin:0 0 8px;overflow-wrap:anywhere;font-size:18px}.aura-resource-actions{display:flex;flex-wrap:wrap;gap:10px;align-items:start;flex-shrink:0}.aura-resource-actions .btn{white-space:nowrap}.aura-resource-delete{max-width:260px}.aura-resource-delete summary{list-style:none;cursor:pointer}.aura-resource-delete form{margin-top:12px}.aura-resource-delete p{font-size:13px}.aura-resource-pagination{margin-top:24px}@media(max-width:600px){.aura-resource-row{align-items:start;flex-direction:column}.aura-resource-actions{width:100%}.aura-resource-filters>div,.aura-resource-upload>div{flex-basis:100%}.aura-resource-upload .btn{width:100%}}
</style>
<section class="aura-resource-library" aria-label="Biblioteca de resurse">
    <form method="GET" action="{{ route($indexRoute) }}" class="card aura-resource-filters">
        <div><label for="resource-search">Caută după titlu</label><input id="resource-search" name="q" value="{{ request('q') }}" placeholder="Caută o resursă..." maxlength="255"></div>
        <div><label for="resource-sort">Sortare</label><select id="resource-sort" name="sort">
            @foreach(['newest' => 'Cele mai recente', 'oldest' => 'Cele mai vechi', 'az' => 'Alfabetic A–Z', 'za' => 'Alfabetic Z–A'] as $value => $label)
            <option value="{{ $value }}" @selected((request('sort') ?: 'newest') === $value)>{{ $label }}</option>
            @endforeach
        </select></div>
        <div><label for="resource-from">Data publicării de la</label><input id="resource-from" type="date" name="from" value="{{ request('from') }}"></div>
        <div><label for="resource-to">Data publicării până la</label><input id="resource-to" type="date" name="to" value="{{ request('to') }}"></div>
        <button class="btn {{ $admin ? 'admin-btn' : '' }}" type="submit">Caută</button><a class="btn secondary" href="{{ route($indexRoute) }}">Resetează filtrele</a>
    </form>
    <div class="aura-resource-list">
    @forelse($documents as $document)
        <article class="card aura-resource-row">
            <div class="aura-resource-info"><h2>{{ $document->title }}</h2><time datetime="{{ $document->published_at->toIso8601String() }}">{{ $document->published_at->timezone('Europe/Bucharest')->format('d.m.Y') }}</time></div>
            <div class="aura-resource-actions">
                <a class="btn {{ $admin ? 'admin-btn' : '' }}" href="{{ route('aura.resources.show', $document) }}" target="_blank" rel="noopener">Vizualizează</a>
                <a class="btn secondary" href="{{ route('aura.resources.download', $document) }}">Descarcă</a>
                @if($admin)
                <details class="aura-resource-delete"><summary class="btn secondary">Șterge</summary>
                    <form method="POST" action="{{ route('aura.admin.resources.destroy', $document) }}">
                        @csrf @method('DELETE')
                        <p>Ștergi acest document? Operațiunea nu poate fi anulată.</p>
                        <button class="btn admin-btn" name="confirmed" value="1" type="submit">Confirmă ștergerea</button>
                    </form>
                </details>
                @endif
            </div>
        </article>
    @empty
        <p class="card" role="status">{{ $hasDocuments ? 'Nu au fost găsite resurse care să corespundă căutării.' : 'Momentan nu există resurse disponibile.' }}</p>
    @endforelse
    </div>
    @if($documents->hasPages())
    <nav class="aura-resource-pagination aura-resource-actions" aria-label="Paginarea resurselor">
        @if($documents->previousPageUrl())<a class="btn secondary" href="{{ $documents->previousPageUrl() }}">Înapoi</a>@endif
        <span>Pagina {{ $documents->currentPage() }} / {{ $documents->lastPage() }}</span>
        @if($documents->nextPageUrl())<a class="btn secondary" href="{{ $documents->nextPageUrl() }}">Înainte</a>@endif
    </nav>
    @endif
</section>
