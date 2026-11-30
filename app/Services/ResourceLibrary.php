<?php

namespace App\Services;

use App\Models\ResourceDocument;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ResourceLibrary
{
    /** @param array<string, mixed> $filters */
    public function listing(array $filters): LengthAwarePaginator
    {
        $query = ResourceDocument::query();
        $search = trim($filters['q'] ?? '');
        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search));
            $query->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
        }
        if (! empty($filters['from'])) {
            $query->where('published_at', '>=', CarbonImmutable::parse($filters['from'], 'Europe/Bucharest')->startOfDay()->utc());
        }
        if (! empty($filters['to'])) {
            $query->where('published_at', '<', CarbonImmutable::parse($filters['to'], 'Europe/Bucharest')->startOfDay()->addDay()->utc());
        }
        [$column, $direction] = match ($filters['sort'] ?? 'newest') {
            'oldest' => ['published_at', 'asc'],
            'az' => ['title', 'asc'],
            'za' => ['title', 'desc'],
            default => ['published_at', 'desc'],
        };

        return $query->orderBy($column, $direction)->orderBy('id')->paginate(12)->withQueryString();
    }

    public function upload(string $title, UploadedFile $pdf): ResourceDocument
    {
        $document = new ResourceDocument;
        $document->id = $document->newUniqueId();
        $path = 'resources/'.$document->id.'.pdf';
        $disk = Storage::disk('local');
        try {
            if ($pdf->storeAs('resources', $document->id.'.pdf', 'local') !== $path) {
                throw new RuntimeException('resource_upload_failed');
            }

            return DB::transaction(function () use ($document, $title, $path): ResourceDocument {
                $document->fill(['title' => trim($title), 'file_path' => $path, 'published_at' => now()]);
                if (! $document->save()) {
                    throw new RuntimeException('resource_record_failed');
                }

                return $document;
            });
        } catch (Throwable $exception) {
            try {
                if (! $disk->delete($path)) {
                    throw new RuntimeException('resource_cleanup_failed');
                }
            } catch (Throwable) {
                Log::error('resources.upload_cleanup_failed', ['document_id' => $document->id]);
            }
            throw $exception;
        }
    }

    public function path(ResourceDocument $document): string
    {
        $expected = 'resources/'.$document->id.'.pdf';
        abort_unless($document->file_path === $expected, 404);

        return $expected;
    }

    public function delete(ResourceDocument $document): void
    {
        $disk = Storage::disk('local');
        $backup = null;
        $path = null;
        $removed = false;
        try {
            DB::transaction(function () use ($document, $disk, &$backup, &$path, &$removed): void {
                $locked = ResourceDocument::lockForUpdate()->findOrFail($document->id);
                $path = $this->path($locked);
                if ($disk->exists($path)) {
                    $backup = $disk->get($path);
                    if (! is_string($backup)) {
                        throw new RuntimeException('resource_backup_failed');
                    }
                }
                if (! $locked->delete()) {
                    throw new RuntimeException('resource_delete_failed');
                }
                if ($backup !== null) {
                    $removed = true;
                    if (! $disk->delete($path)) {
                        throw new RuntimeException('resource_file_delete_failed');
                    }
                }
            });
        } catch (Throwable $exception) {
            if ($removed) {
                try {
                    if (! $disk->exists($path) && ! $disk->put($path, $backup)) {
                        throw new RuntimeException('resource_restore_failed');
                    }
                } catch (Throwable) {
                    Log::critical('resources.delete_restore_failed', ['document_id' => $document->id]);
                }
            }
            throw $exception;
        }
    }
}
