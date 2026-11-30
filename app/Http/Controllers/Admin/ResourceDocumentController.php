<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResourceFilterRequest;
use App\Http\Requests\StoreResourceDocumentRequest;
use App\Models\ResourceDocument;
use App\Services\ResourceLibrary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class ResourceDocumentController extends Controller
{
    public function index(ResourceFilterRequest $request, ResourceLibrary $library): View
    {
        return view('admin.pages.resources', [
            'documents' => $library->listing($request->validated()),
            'hasDocuments' => ResourceDocument::query()->exists(),
            'demoData' => ['nav' => json_decode(file_get_contents(resource_path('data/admin-navigation.json')), true, 512, JSON_THROW_ON_ERROR)],
            'demoPage' => 'resources', 'pageTitle' => 'Resurse', 'auraAdminServerRendered' => true, 'resourceLibrary' => true,
        ]);
    }

    public function store(StoreResourceDocumentRequest $request, ResourceLibrary $library): RedirectResponse
    {
        try {
            $library->upload($request->validated('title'), $request->file('pdf'));
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors(['pdf' => 'Documentul nu a putut fi încărcat. Încearcă din nou.'])->onlyInput('title');
        }

        return redirect()->route('aura.admin.resources')->with('status', 'Documentul a fost încărcat.');
    }

    public function destroy(Request $request, ResourceDocument $document, ResourceLibrary $library): RedirectResponse
    {
        $request->validate(['confirmed' => ['required', 'accepted']], [
            'confirmed.required' => 'Confirmă ștergerea documentului.', 'confirmed.accepted' => 'Confirmă ștergerea documentului.',
        ]);
        try {
            $library->delete($document);
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors(['resource' => 'Documentul nu a putut fi șters. Încearcă din nou.']);
        }

        return redirect()->route('aura.admin.resources')->with('status', 'Documentul a fost șters.');
    }
}
