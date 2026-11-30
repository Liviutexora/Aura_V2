<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreResourceDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255', 'not_regex:/\A\s*\z/u'],
            'pdf' => ['bail', 'required', 'file', 'mimes:pdf', 'mimetypes:application/pdf', 'extensions:pdf', 'max:'.config('resources.max_pdf_kb'),
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile || file_get_contents($value->getRealPath(), false, null, 0, 5) !== '%PDF-') {
                        $fail('Fișierul trebuie să fie un document PDF valid.');
                    }
                },
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'title.required' => 'Introdu titlul documentului.',
            'title.not_regex' => 'Introdu titlul documentului.',
            'pdf.required' => 'Selectează un document PDF.',
            'pdf.mimes' => 'Sunt permise numai documente PDF.',
            'pdf.mimetypes' => 'Fișierul trebuie să fie un document PDF valid.',
            'pdf.extensions' => 'Fișierul trebuie să aibă extensia .pdf.',
            'pdf.max' => 'Fișierul PDF depășește limita de '.(config('resources.max_pdf_kb') / 1024).' MB.',
        ];
    }
}
