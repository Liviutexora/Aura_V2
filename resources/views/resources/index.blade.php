@extends('layouts.project')
@section('project-content')
<div class="heading"><div><div class="eyebrow">BIBLIOTECA AURA</div><h1>Resurse</h1></div></div>
<x-aura.resource-library :documents="$documents" :has-documents="$hasDocuments" />
@endsection
