<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\EligibilityRule;
use App\Models\MissionTemplate;
use App\Models\MissionTemplateStep;
use App\Models\Opportunity;
use App\Models\ResourceDocument;
use App\Models\User;
use Database\Seeders\SaltBankBlackFriday2026Seeder;
use Database\Seeders\SaltBankDecember2026Seeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SaltBankDecember2026SeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const RESOURCE_TITLE = 'Salt Bank – Regulamentul campaniei – Decembrie 2026 (versiunea 32)';

    private const LOCAL_SNAPSHOT_SHA256 = '493961125864acb13089dac4f2658dc685206859021558c5040d42812a38cc0f';

    protected function setUp(): void
    {
        parent::setUp();

        if (! app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Aceste teste se execută exclusiv pe SQLite :memory:.');
        }
    }

    public function test_import_reproduces_the_local_configuration_without_personal_data_or_notifications(): void
    {
        $this->travelTo('2026-12-04 12:00:00');
        User::factory()->create(['role' => 'user', 'status' => 'active', 'referral_code' => (string) Str::uuid()]);
        $admin = $this->createAdmin();
        $usersBefore = $this->rows('users');
        Storage::fake('local');
        Notification::fake();
        Mail::fake();
        Queue::fake();
        Event::fake([
            'eloquent.created: '.Category::class,
            'eloquent.created: '.Opportunity::class,
            'eloquent.created: '.EligibilityRule::class,
            'eloquent.created: '.MissionTemplate::class,
            'eloquent.created: '.MissionTemplateStep::class,
            'eloquent.created: '.ResourceDocument::class,
        ]);
        Http::preventStrayRequests();

        $this->seed(SaltBankDecember2026Seeder::class);

        $opportunity = Opportunity::sole();
        $this->assertSame(self::LOCAL_SNAPSHOT_SHA256, hash('sha256', json_encode(
            $this->canonicalize($this->campaignSnapshot($opportunity)),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )), json_encode($this->canonicalize($this->campaignSnapshot($opportunity)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->assertSame($admin->id, $opportunity->created_by);
        $this->assertSame($admin->id, $opportunity->updated_by);
        $steps = $opportunity->templates()->sole()->steps;
        $this->assertSame($steps[1]->id, $steps[2]->anchor_step_id);
        $this->assertSame($usersBefore, $this->rows('users'));
        foreach (['projects', 'project_missions', 'project_mission_steps', 'project_events', 'user_memberships',
            'notification_outbox', 'notifications', 'push_deliveries'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Event::assertNothingDispatched();
        Storage::disk('local')->assertExists(ResourceDocument::sole()->file_path);
    }

    public function test_repeated_import_preserves_black_friday_shared_rules_and_all_existing_records(): void
    {
        $this->travelTo('2026-12-04 12:00:00');
        $this->createAdmin();
        Storage::fake('local');
        $category = Category::create([
            'name' => 'Oportunitati Bancare', 'slug' => 'oportunitati-bancare',
            'description' => 'Descriere comună păstrată', 'visibility' => 'all', 'status' => 'active',
        ]);
        $category->rules()->create([
            'name' => 'Regulă comună păstrată', 'conditions_text' => 'Cont AURA activ',
            'visibility' => 'all', 'check_method' => 'system', 'criterion_code' => 'active_account', 'status' => 'active',
        ]);
        $this->seed(SaltBankBlackFriday2026Seeder::class);
        $protected = [];
        foreach (['users', 'categories', 'opportunities', 'eligibility_rules', 'mission_templates', 'mission_template_steps'] as $table) {
            $protected[$table] = $this->rows($table);
        }

        $this->seed(SaltBankDecember2026Seeder::class);

        foreach ($protected as $table => $records) {
            $this->assertSame($records, $this->rows($table, array_column($records, 'id')));
        }
        $firstImport = [];
        foreach ([...array_keys($protected), 'resource_documents'] as $table) {
            $firstImport[$table] = $this->rows($table);
        }
        $firstFiles = Storage::disk('local')->allFiles();

        $this->seed(SaltBankDecember2026Seeder::class);

        foreach ($firstImport as $table => $records) {
            $this->assertSame($records, $this->rows($table));
        }
        $this->assertSame($firstFiles, Storage::disk('local')->allFiles());
    }

    public function test_missing_administrator_rolls_back_the_new_category(): void
    {
        Storage::fake('local');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Importul necesită un cont SUPER ADMIN activ');

        try {
            $this->seed(SaltBankDecember2026Seeder::class);
        } finally {
            $this->assertNoCampaignRecords();
            $this->assertDatabaseCount('categories', 0);
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
    }

    #[TestWith(['paused', 'all'])]
    #[TestWith(['active', 'premium'])]
    public function test_incompatible_shared_category_is_preserved_and_import_is_rejected(string $status, string $visibility): void
    {
        $this->createAdmin();
        Storage::fake('local');
        $category = Category::create([
            'name' => 'Oportunitati Bancare', 'slug' => 'oportunitati-bancare',
            'visibility' => $visibility, 'status' => $status,
        ]);
        $before = $category->fresh()->getRawOriginal();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('trebuie să fie activă și vizibilă tuturor');

        try {
            $this->seed(SaltBankDecember2026Seeder::class);
        } finally {
            $this->assertSame($before, $category->fresh()->getRawOriginal());
            $this->assertNoCampaignRecords();
        }
    }

    public function test_existing_identical_resource_is_reused_without_changing_its_metadata(): void
    {
        $this->createAdmin();
        $disk = Storage::fake('local');
        $document = ResourceDocument::factory()->create([
            'title' => self::RESOURCE_TITLE, 'published_at' => '2026-12-03 09:12:51',
        ]);
        $disk->put($document->file_path, file_get_contents(database_path('seeders/SaltBankDecember2026.pdf')));
        $before = $document->getRawOriginal();

        $this->seed(SaltBankDecember2026Seeder::class);

        $this->assertDatabaseCount('resource_documents', 1);
        $this->assertSame($before, $document->fresh()->getRawOriginal());
        $this->assertSame([$document->file_path], $disk->allFiles());
        $this->assertDatabaseCount('opportunities', 1);
    }

    public function test_different_existing_resource_is_preserved_and_campaign_import_rolls_back(): void
    {
        $this->createAdmin();
        $disk = Storage::fake('local');
        $document = ResourceDocument::factory()->create([
            'title' => self::RESOURCE_TITLE, 'published_at' => '2026-12-03 09:12:51',
        ]);
        $disk->put($document->file_path, 'Resursă existentă diferită');
        $before = $document->getRawOriginal();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Regulamentul existent diferă');

        try {
            $this->seed(SaltBankDecember2026Seeder::class);
        } finally {
            foreach (['opportunities', 'eligibility_rules', 'mission_templates', 'mission_template_steps'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
            $this->assertSame($before, $document->fresh()->getRawOriginal());
            $this->assertSame('Resursă existentă diferită', $disk->get($document->file_path));
        }
    }

    public function test_database_failure_after_pdf_copy_rolls_back_records_and_removes_only_the_new_file(): void
    {
        $this->createAdmin();
        $disk = Storage::fake('local');
        $disk->put('resources/existing.pdf', 'Fișier existent păstrat');
        DB::unprepared("CREATE TRIGGER reject_december_resource BEFORE INSERT ON resource_documents BEGIN SELECT RAISE(ABORT, 'isolated rollback test'); END");
        $this->expectException(QueryException::class);

        try {
            $this->seed(SaltBankDecember2026Seeder::class);
        } finally {
            $this->assertNoCampaignRecords();
            $this->assertDatabaseCount('categories', 0);
            $this->assertSame(['resources/existing.pdf'], $disk->allFiles());
            $this->assertSame('Fișier existent păstrat', $disk->get('resources/existing.pdf'));
        }
    }

    private function createAdmin(): User
    {
        return User::factory()->create([
            'role' => 'super_admin', 'status' => 'active', 'referral_code' => (string) Str::uuid(),
        ]);
    }

    private function assertNoCampaignRecords(): void
    {
        foreach (['opportunities', 'eligibility_rules', 'mission_templates', 'mission_template_steps', 'resource_documents'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    /**
     * @param  list<int|string>|null  $ids
     * @return list<array<string, mixed>>
     */
    private function rows(string $table, ?array $ids = null): array
    {
        return DB::table($table)->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    /**
     * @return array{category: array<string, mixed>, opportunity: array<string, mixed>, eligibility_rules: list<array<string, mixed>>, missions: list<array<string, mixed>>, resource: array{title: string, published_at: string, sha256: string}}
     */
    private function campaignSnapshot(Opportunity $opportunity): array
    {
        $templates = $opportunity->templates()->with('steps')->orderBy('position')->get();
        $references = [];
        foreach ($templates as $template) {
            foreach ($template->steps as $step) {
                $references[$step->id] = ['mission_position' => $template->position, 'step_position' => $step->position];
            }
        }
        $missions = [];
        foreach ($templates as $template) {
            $definition = Arr::except($template->getRawOriginal(), ['id', 'opportunity_id', 'anchor_step_id']);
            $definition['deadline_on'] = $template->deadline_on?->toDateString();
            $definition['anchor_step'] = $references[$template->anchor_step_id] ?? null;
            $definition['steps'] = $template->steps->map(fn (MissionTemplateStep $step): array => [
                ...Arr::except($step->getRawOriginal(), ['id', 'template_id', 'anchor_step_id']),
                'deadline_on' => $step->deadline_on?->toDateString(),
                'anchor_step' => $references[$step->anchor_step_id] ?? null,
            ])->all();
            $missions[] = $definition;
        }
        $document = ResourceDocument::where('title', self::RESOURCE_TITLE)->sole();

        return [
            'category' => Arr::only($opportunity->category->getRawOriginal(), ['name', 'slug', 'description', 'color', 'visibility', 'status']),
            'opportunity' => Arr::except($opportunity->getRawOriginal(), ['id', 'category_id', 'created_by', 'updated_by']),
            'eligibility_rules' => $opportunity->rules()->orderBy('id')->get()
                ->map(fn (EligibilityRule $rule): array => Arr::except($rule->getRawOriginal(), ['id', 'category_id', 'opportunity_id']))->all(),
            'missions' => $missions,
            'resource' => [
                'title' => $document->title, 'published_at' => $document->getRawOriginal('published_at'),
                'sha256' => hash('sha256', Storage::disk('local')->get($document->file_path)),
            ],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }
}
