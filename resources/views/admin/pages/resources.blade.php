@extends('admin.layouts.app')
@section('content')
<style>
.aura-admin-resources{--resource-control-height:44px}
.aura-admin-resources .aura-resource-upload,.aura-admin-resources .aura-resource-filters{align-items:flex-end;gap:16px}
.aura-admin-resources .aura-resource-upload input,.aura-admin-resources .aura-resource-filters input,.aura-admin-resources .aura-resource-filters select,.aura-admin-resources .aura-resource-upload>.btn,.aura-admin-resources .aura-resource-filters>.btn{height:var(--resource-control-height);min-height:var(--resource-control-height);box-sizing:border-box;margin:0}
.aura-admin-resources .aura-resource-upload>.btn,.aura-admin-resources .aura-resource-filters>.btn{padding:0 16px;line-height:1.2;flex-shrink:0}
.aura-admin-resources .aura-resource-upload input[type=file]{padding:7px 10px}
.aura-admin-resources .aura-resource-row>.aura-resource-actions{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));align-items:start;gap:10px;width:360px;max-width:100%}
.aura-admin-resources .aura-resource-row>.aura-resource-actions>.btn,.aura-admin-resources .aura-resource-delete>summary{display:flex;align-items:center;justify-content:center;width:100%;height:var(--resource-control-height);min-height:var(--resource-control-height);box-sizing:border-box;margin:0;padding:0 8px;font-size:11px;font-weight:800;line-height:1.2;border-radius:9px}
.aura-admin-resources .btn:hover{transform:none}
.aura-admin-resources .aura-resource-delete{position:relative;width:100%;min-width:0;max-width:none;margin:0;padding:0;border:0}
.aura-admin-resources .aura-resource-delete>summary::-webkit-details-marker{display:none}
.aura-admin-resources .aura-resource-delete>summary,.aura-admin-resources .aura-resource-delete form .btn{background:linear-gradient(110deg,#c8324a,#a52238);border:1px solid #e9657a;color:#fff4f6;box-shadow:0 0 16px #c8324a20;transition:background .15s,border-color .15s,box-shadow .15s}
.aura-admin-resources .aura-resource-delete>summary:hover,.aura-admin-resources .aura-resource-delete form .btn:hover{background:linear-gradient(110deg,#df4059,#be2941);border-color:#ff8b9d;box-shadow:0 0 18px #df405938;filter:none}
.aura-admin-resources .aura-resource-delete>summary:focus-visible{outline:2px solid #ff8b9d;outline-offset:3px}
.aura-admin-resources .aura-resource-delete form{position:absolute;right:0;top:calc(100% + 10px);z-index:5;width:min(280px,calc(100vw - 64px));box-sizing:border-box;margin:0;padding:16px;border:1px solid #ba7ef05e;border-radius:12px;background:#18132c;box-shadow:0 12px 30px #0006}
.aura-admin-resources .aura-resource-delete form p{margin:0 0 12px;line-height:1.5}
.aura-admin-resources .aura-resource-delete form .btn{width:100%;min-height:var(--resource-control-height);padding:10px;white-space:normal}
@media(max-width:600px){.aura-admin-resources .aura-resource-row>.aura-resource-actions{width:100%}.aura-admin-resources .aura-resource-row>.aura-resource-actions>.btn,.aura-admin-resources .aura-resource-delete>summary{font-size:clamp(10px,2.8vw,11px);padding:0 4px}}
</style>
<div class="aura-admin-resources">
<div class="admin-heading"><div><h1>Resurse</h1><p>Biblioteca de documente PDF AURA.</p></div></div>
@if(session('status'))<p class="admin-notice" role="status">{{ session('status') }}</p>@endif
@if($errors->any())<div class="admin-notice error-state" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<x-aura-admin::card class="admin-card">
    <form method="POST" action="{{ route('aura.admin.resources.store') }}" enctype="multipart/form-data" class="aura-resource-upload">
        @csrf
        <div><label for="resource-title">Titlul documentului</label><input id="resource-title" name="title" value="{{ old('title') }}" required maxlength="255"></div>
        <div><label for="resource-pdf">Fișierul PDF (maximum {{ config('resources.max_pdf_kb') / 1024 }} MB)</label><input id="resource-pdf" name="pdf" type="file" accept=".pdf,application/pdf" required></div>
        <button class="btn admin-btn" type="submit">Încarcă documentul</button>
    </form>
</x-aura-admin::card>
<x-aura.resource-library :documents="$documents" :has-documents="$hasDocuments" :admin="true" />
</div>
@endsection
