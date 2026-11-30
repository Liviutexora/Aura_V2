<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResourceFilterRequest;
use App\Models\ResourceDocument;
use App\Services\ResourceLibrary;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResourceDocumentController extends Controller
{
    public function index(ResourceFilterRequest $request, ResourceLibrary $library): View
    {
        return view('resources.index', [
            'documents' => $library->listing($request->validated()),
            'hasDocuments' => ResourceDocument::query()->exists(),
        ]);
    }

    public function show(ResourceDocument $document, ResourceLibrary $library): StreamedResponse
    {
        return $this->file($document, $library, false);
    }

    public function download(ResourceDocument $document, ResourceLibrary $library): StreamedResponse
    {
        return $this->file($document, $library, true);
    }

    private function file(ResourceDocument $document, ResourceLibrary $library, bool $download): StreamedResponse
    {
        $path = $library->path($document);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);
        $filename = (mb_substr(Str::slug($document->title), 0, 180) ?: 'resursa').'.pdf';
        $headers = ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache', 'Referrer-Policy' => 'no-referrer'];

        return $download ? $disk->download($path, $filename, $headers) : $disk->response($path, $filename, $headers);
    }
}
