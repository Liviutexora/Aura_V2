<?php

namespace Tests\Feature;

use App\Models\ResourceDocument;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class ResourceLibraryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Count 0 /Kids [] >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_super_admin_uploads_a_private_pdf_with_generated_identity_and_publication_date(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(12, 0));
        $this->actingAs($this->actor('super_admin'))->post('/admin/resources', [
            'title' => 'Ghid AURA', 'pdf' => $this->pdf('original.php.pdf'),
            'id' => (string) Str::uuid(), 'file_path' => '../../public/evil.php', 'published_at' => '2000-01-01',
        ])->assertRedirectToRoute('aura.admin.resources')->assertSessionHas('status');
        $document = ResourceDocument::sole();
        $this->assertTrue(Str::isUuid($document->id));
        $this->assertSame('resources/'.$document->id.'.pdf', $document->file_path);
        $this->assertSame('2026-11-30 12:00:00', $document->published_at->format('Y-m-d H:i:s'));
        Storage::disk('local')->assertExists($document->file_path);
        Storage::disk('public')->assertDirectoryEmpty('/');
        $this->assertSame(self::PDF, Storage::disk('local')->get($document->file_path));
        $this->assertArrayNotHasKey('file_path', $document->toArray());
        $this->actingAs($this->actor())->get('/resources')->assertOk()->assertSee('Ghid AURA')->assertSee('30.11.2026');
    }

    #[TestWith(['file.pdf', 'not a pdf'])]
    #[TestWith(['file.pdf', '<html>Fake PDF</html>'])]
    #[TestWith(['file.php', self::PDF])]
    public function test_invalid_content_or_extension_is_rejected(string $name, string $content): void
    {
        Storage::fake('local');
        $this->actingAs($this->actor('super_admin'))->post('/admin/resources', [
            'title' => 'Document', 'pdf' => UploadedFile::fake()->createWithContent($name, $content),
        ])->assertSessionHasErrors('pdf');
        $this->assertDatabaseCount('resource_documents', 0);
        Storage::disk('local')->assertDirectoryEmpty('/');
    }

    public function test_upload_requires_a_title_pdf_and_respects_the_configured_size_limit(): void
    {
        Storage::fake('local');
        $this->actingAs($this->actor('super_admin'))->post('/admin/resources')->assertSessionHasErrors(['title', 'pdf']);
        config()->set('resources.max_pdf_kb', 25 * 1024);
        $this->post('/admin/resources', ['title' => 'Oversized', 'pdf' => $this->pdf('large.pdf')->size(25 * 1024 + 1)])
            ->assertSessionHasErrors(['pdf' => 'Fișierul PDF depășește limita de 25 MB.']);
        $this->post('/admin/resources', ['title' => '   ', 'pdf' => $this->pdf()])->assertSessionHasErrors('title');
        $this->assertDatabaseCount('resource_documents', 0);
        Storage::disk('local')->assertDirectoryEmpty('/');
    }

    #[TestWith([10241, true])]
    #[TestWith([102400, true])]
    #[TestWith([102401, false])]
    public function test_default_limit_accepts_up_to_one_hundred_mb_and_rejects_larger_pdfs(int $kilobytes, bool $allowed): void
    {
        Storage::fake('local');
        $this->assertSame(102400, config('resources.max_pdf_kb'));
        $this->actingAs($this->actor('super_admin'))->get('/admin/resources')->assertOk()->assertSee('maximum 100 MB');
        $response = $this->post('/admin/resources', ['title' => 'Limit test', 'pdf' => $this->pdf()->size($kilobytes)]);
        if ($allowed) {
            $response->assertRedirectToRoute('aura.admin.resources')->assertSessionHasNoErrors();
            $this->assertDatabaseCount('resource_documents', 1);
            Storage::disk('local')->assertExists(ResourceDocument::sole()->file_path);
        } else {
            $response->assertSessionHasErrors(['pdf' => 'Fișierul PDF depășește limita de 100 MB.']);
            $this->assertDatabaseCount('resource_documents', 0);
            Storage::disk('local')->assertDirectoryEmpty('/');
        }
    }

    public function test_lists_empty_and_filtered_empty_states_and_escapes_titles(): void
    {
        $this->actingAs($this->actor())->get('/resources')->assertOk()->assertSee('Momentan nu există resurse disponibile.');
        $document = ResourceDocument::factory()->create(['title' => '<script>alert(1)</script>']);
        $this->get('/resources?q=missing')->assertOk()->assertSee('Nu au fost găsite resurse care să corespundă căutării.');
        $this->get('/resources')->assertOk()->assertSee($document->title)->assertDontSee($document->title, false)
            ->assertSee('Vizualizează')->assertSee('Descarcă')->assertDontSee('Șterge')
            ->assertDontSee($document->file_path, false)->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    }

    #[TestWith(['user', '/resources'])]
    #[TestWith(['super_admin', '/admin/resources'])]
    public function test_search_sort_and_date_filters_combine_for_both_interfaces(string $role, string $path): void
    {
        $this->actingAs($this->actor($role));
        ResourceDocument::factory()->create(['title' => 'Ghid Alpha', 'published_at' => '2026-11-10 12:00:00']);
        ResourceDocument::factory()->create(['title' => 'Ghid Zeta', 'published_at' => '2026-11-20 12:00:00']);
        ResourceDocument::factory()->create(['title' => 'Ghid Beta', 'published_at' => '2026-11-30 12:00:00']);
        ResourceDocument::factory()->create(['title' => 'Alt document', 'published_at' => '2026-11-25 12:00:00']);
        $this->get($path.'?q=hID&from=2026-11-15&to=2026-11-30&sort=az')->assertOk()
            ->assertViewHas('documents', fn ($list) => $list->pluck('title')->all() === ['Ghid Beta', 'Ghid Zeta']);
        foreach ([
            'newest' => ['Ghid Beta', 'Ghid Zeta', 'Ghid Alpha'],
            'oldest' => ['Ghid Alpha', 'Ghid Zeta', 'Ghid Beta'],
            'az' => ['Ghid Alpha', 'Ghid Beta', 'Ghid Zeta'],
            'za' => ['Ghid Zeta', 'Ghid Beta', 'Ghid Alpha'],
        ] as $sort => $titles) {
            $this->get($path.'?q=ghid&sort='.$sort)->assertOk()->assertViewHas('documents', fn ($list) => $list->pluck('title')->all() === $titles);
        }
        $this->get($path.'?q=ghid')->assertOk()->assertViewHas('documents', fn ($list) => $list->first()->title === 'Ghid Beta');
    }

    public function test_date_boundaries_use_the_displayed_romanian_calendar_and_work_independently(): void
    {
        $this->actingAs($this->actor());
        ResourceDocument::factory()->create(['title' => 'Before', 'published_at' => '2026-11-29 21:59:59']);
        ResourceDocument::factory()->create(['title' => 'Start', 'published_at' => '2026-11-29 22:00:00']);
        ResourceDocument::factory()->create(['title' => 'End', 'published_at' => '2026-11-30 21:59:59']);
        ResourceDocument::factory()->create(['title' => 'After', 'published_at' => '2026-11-30 22:00:00']);
        $this->get('/resources?from=2026-11-30&to=2026-11-30')->assertOk()->assertViewHas('documents', fn ($list) => $list->count() === 2);
        $this->get('/resources?to=2026-11-30')->assertOk()->assertViewHas('documents', fn ($list) => $list->count() === 3);
        $this->get('/resources?from=2026-11-30')->assertOk()->assertViewHas('documents', fn ($list) => $list->count() === 3);
        $this->getJson('/resources?from=2026-12-01&to=2026-11-30')->assertUnprocessable();
        $this->getJson('/resources?sort=title;DROP+TABLE+users')->assertUnprocessable();
        $this->getJson('/resources?from=wrong')->assertUnprocessable();
    }

    public function test_literal_search_characters_do_not_expand_into_wildcards_and_zero_is_searchable(): void
    {
        $this->actingAs($this->actor());
        ResourceDocument::factory()->create(['title' => '100% venit_0']);
        ResourceDocument::factory()->create(['title' => 'Ghid AURA']);
        foreach (['%', '_', '0'] as $term) {
            $this->get('/resources?q='.urlencode($term))->assertOk()->assertViewHas('documents', fn ($list) => $list->count() === 1);
        }
    }

    public function test_pagination_preserves_the_active_search_and_sort(): void
    {
        $this->actingAs($this->actor());
        ResourceDocument::factory()->count(13)->create(['title' => 'Ghid']);
        $this->get('/resources?q=ghid&sort=oldest')->assertOk()->assertSee('Înainte')
            ->assertViewHas('documents', fn ($list) => $list->count() === 12 && str_contains($list->nextPageUrl(), 'q=ghid') && str_contains($list->nextPageUrl(), 'sort=oldest'));
        $this->get('/resources?q=ghid&sort=oldest&page=2')->assertOk()->assertSee('Înapoi')
            ->assertViewHas('documents', fn ($list) => $list->count() === 1);
    }

    #[TestWith(['view', 'inline'])]
    #[TestWith(['download', 'attachment'])]
    public function test_authenticated_users_can_view_and_download_private_pdf(string $action, string $disposition): void
    {
        Storage::fake('local');
        $document = $this->storedDocument();
        $response = $this->actingAs($this->actor())->get('/resources/'.$document->id.'/'.$action)
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->assertStringStartsWith($disposition.';', $response->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $response->streamedContent());
    }

    public function test_super_admin_confirms_deletion_and_old_document_urls_become_inaccessible(): void
    {
        Storage::fake('local');
        $document = $this->storedDocument();
        $this->actingAs($this->actor('super_admin'))->get('/admin/resources')->assertOk()
            ->assertSee('Confirmă ștergerea')->assertSee('name="confirmed"', false);
        $this->delete('/admin/resources/'.$document->id)->assertSessionHasErrors('confirmed');
        $this->assertModelExists($document);
        $this->delete('/admin/resources/'.$document->id, ['confirmed' => '1'])->assertRedirectToRoute('aura.admin.resources');
        $this->assertModelMissing($document);
        Storage::disk('local')->assertMissing($document->file_path);
        $this->get('/resources/'.$document->id.'/view')->assertNotFound();
        $this->get('/resources/'.$document->id.'/download')->assertNotFound();
        $this->get('/admin/resources/'.$document->id.'/edit')->assertNotFound();
    }

    public function test_guests_cannot_list_view_download_upload_or_delete_resources(): void
    {
        Storage::fake('local');
        $document = $this->storedDocument();
        foreach (['/resources', '/resources/'.$document->id.'/view', '/resources/'.$document->id.'/download'] as $url) {
            $this->get($url)->assertRedirectToRoute('aura.login');
        }
        $this->get('/admin/resources')->assertRedirectToRoute('aura.admin.login');
        $this->post('/admin/resources', ['title' => 'No', 'pdf' => $this->pdf()])->assertRedirectToRoute('aura.admin.login');
        $this->delete('/admin/resources/'.$document->id, ['confirmed' => 1])->assertRedirectToRoute('aura.admin.login');
        $this->assertModelExists($document);
        Storage::disk('local')->assertExists($document->file_path);
    }

    #[TestWith(['user'])]
    #[TestWith(['admin'])]
    public function test_user_and_admin_cannot_manage_resources(string $role): void
    {
        Storage::fake('local');
        $document = $this->storedDocument();
        $this->actingAs($this->actor($role))->get('/admin/resources')->assertForbidden();
        $this->post('/admin/resources', ['title' => 'No', 'pdf' => $this->pdf()])->assertForbidden();
        $this->delete('/admin/resources/'.$document->id, ['confirmed' => 1])->assertForbidden();
        $this->get('/resources')->assertOk();
        $this->assertDatabaseCount('resource_documents', 1);
        Storage::disk('local')->assertExists($document->file_path);
    }

    #[TestWith(['inactive', true, 403])]
    #[TestWith(['suspended', true, 403])]
    #[TestWith(['active', false, 302])]
    public function test_account_status_and_email_verification_remain_required(string $status, bool $verified, int $expected): void
    {
        $actor = User::factory()->create(['role' => 'user', 'status' => $status, 'email_verified_at' => $verified ? now() : null]);
        $this->actingAs($actor)->get('/resources')->assertStatus($expected);
    }

    public function test_csrf_is_required_for_administrative_writes(): void
    {
        Storage::fake('local');
        $document = $this->storedDocument();
        $this->actingAs($this->actor('super_admin'));
        $previous = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $this->post('/admin/resources', ['title' => 'No', 'pdf' => $this->pdf()])->assertStatus(419);
            $this->delete('/admin/resources/'.$document->id, ['confirmed' => 1])->assertStatus(419);
        } finally {
            $this->app['env'] = $previous;
        }
        $this->assertDatabaseCount('resource_documents', 1);
        Storage::disk('local')->assertExists($document->file_path);
    }

    #[TestWith(['creating'])]
    #[TestWith(['saved'])]
    public function test_database_failure_during_upload_cleans_the_file(string $stage): void
    {
        Storage::fake('local');
        $event = 'eloquent.'.$stage.': '.ResourceDocument::class;
        Event::listen($event, static fn () => throw new RuntimeException('controlled_insert_failure'));
        try {
            $this->actingAs($this->actor('super_admin'))->post('/admin/resources', ['title' => 'Failure', 'pdf' => $this->pdf()])
                ->assertSessionHasErrors('pdf');
        } finally {
            Event::forget($event);
        }
        $this->assertDatabaseCount('resource_documents', 0);
        Storage::disk('local')->assertDirectoryEmpty('/');
    }

    public function test_a_partially_written_failed_upload_is_cleaned_without_a_database_record(): void
    {
        $real = Storage::fake('local');
        $proxy = Mockery::mock(FilesystemAdapter::class);
        $proxy->shouldReceive('putFileAs')->once()->andReturnUsing(function ($directory, $file, $name, $options = []) use ($real): bool {
            $real->putFileAs($directory, $file, $name, $options);

            return false;
        });
        $proxy->shouldReceive('delete')->once()->andReturnUsing(fn ($path) => $real->delete($path));
        Storage::shouldReceive('disk')->with('local')->andReturn($proxy);
        $this->actingAs($this->actor('super_admin'))->post('/admin/resources', ['title' => 'Failure', 'pdf' => $this->pdf()])
            ->assertSessionHasErrors('pdf');
        $this->assertDatabaseCount('resource_documents', 0);
        $real->assertDirectoryEmpty('/');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_failed_deletion_preserves_the_record_and_restores_the_pdf_if_needed(bool $removedBeforeFailure): void
    {
        $real = Storage::fake('local');
        $document = $this->storedDocument();
        $proxy = Mockery::mock(FilesystemAdapter::class);
        $proxy->shouldReceive('exists')->with($document->file_path)->andReturnUsing(fn () => $real->exists($document->file_path));
        $proxy->shouldReceive('get')->with($document->file_path)->andReturn(self::PDF);
        $proxy->shouldReceive('delete')->with($document->file_path)->andReturnUsing(function () use ($real, $document, $removedBeforeFailure): bool {
            if ($removedBeforeFailure) {
                $real->delete($document->file_path);
                throw new RuntimeException('controlled_after_delete_failure');
            }

            return false;
        });
        if ($removedBeforeFailure) {
            $proxy->shouldReceive('put')->once()->with($document->file_path, self::PDF)->andReturnUsing(fn () => $real->put($document->file_path, self::PDF));
        }
        Storage::shouldReceive('disk')->with('local')->andReturn($proxy);
        $this->actingAs($this->actor('super_admin'))->delete('/admin/resources/'.$document->id, ['confirmed' => 1])->assertSessionHasErrors('resource');
        $this->assertModelExists($document);
        $this->assertSame(self::PDF, $real->get($document->file_path));
    }

    public function test_a_corrupted_path_cannot_read_or_delete_another_private_file(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('mission-evidence/other.pdf', self::PDF);
        $document = ResourceDocument::factory()->create(['file_path' => 'mission-evidence/other.pdf']);
        $this->actingAs($this->actor('super_admin'))->get('/resources/'.$document->id.'/view')->assertNotFound();
        $this->delete('/admin/resources/'.$document->id, ['confirmed' => 1])->assertSessionHasErrors('resource');
        Storage::disk('local')->assertExists('mission-evidence/other.pdf');
        $this->assertModelExists($document);
    }

    public function test_navigation_keeps_the_requested_order_and_pwa_never_caches_resources(): void
    {
        $this->actingAs($this->actor())->get('/resources')->assertOk()->assertSeeInOrder(['>Recomandări</a>', '>Resurse</a>', '>Aplicațiile mele</a>'], false);
        $this->actingAs($this->actor('super_admin'))->get('/admin/resources')->assertOk()->assertSee('Resurse')
            ->assertDontSee('Interfață demonstrativă');
        $worker = $this->get('/sw.js')->assertOk()->getContent();
        $this->assertStringNotContainsString("'/resources',", $worker);
        $this->assertStringNotContainsString('resources/*.pdf', $worker);
    }

    private function actor(string $role = 'user'): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active']);
    }

    private function pdf(string $name = 'document.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF);
    }

    private function storedDocument(): ResourceDocument
    {
        $document = ResourceDocument::factory()->create(['title' => 'Ghid AURA']);
        Storage::disk('local')->put($document->file_path, self::PDF);

        return $document;
    }
}
