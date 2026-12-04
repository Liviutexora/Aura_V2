<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Opportunity;
use App\Models\ResourceDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Configuration exported from LOCAL on 4 December 2026.
 * The source campaign has an Explorer path only; personal projects are excluded.
 */
class SaltBankDecember2026Seeder extends Seeder
{
    private const CATEGORY = [
        'name' => 'Oportunitati Bancare',
        'slug' => 'oportunitati-bancare',
        'description' => null,
        'color' => null,
        'visibility' => 'all',
        'status' => 'active',
    ];

    private const OPPORTUNITY = [
        'title' => 'Salt Bank – Explorator',
        'summary' => 'Până la 100 lei cashback pentru clienții noi.',
        'provider' => 'Salt Bank S.A.',
        'source_label' => 'Regulament oficial Salt Bank – versiunea 32/27.11.2026',
        'source_url' => 'https://salt.bank/storage/app/efsfiles/media/documents/campanie-MGM-recomanda-un-prieten.pdf',
        'geography' => null,
        'eligibility_text' => 'Client nou eligibil Salt Bank, cu vârsta de minimum 18 ani și cont principal în lei.',
        'instructions' => 'Consultă regulamentul campaniei din secțiunea Resurse.',
        'terms' => 'Consultă regulamentul campaniei din secțiunea Resurse.',
        'difficulty' => 'Ușor',
        'estimated_minutes' => 15,
        'icon' => null,
        'image_path' => null,
        'is_featured' => 0,
        'starts_at' => '2026-11-30 22:00:00',
        'ends_at' => '2026-12-31 22:00:00',
        'project_due_on' => null,
        'project_duration_days' => null,
        'participation_limit' => null,
        'status' => 'published',
        'version' => 2,
        'reward_type' => 'cashback',
        'reward_unit' => 'money',
        'reward_amount_minor' => 10000,
        'reward_currency' => 'RON',
        'reward_bps' => null,
        'reward_label' => 'Până la 100 lei cashback',
        'payer' => 'Salt Bank S.A.',
        'created_at' => '2026-12-03 09:12:51',
        'updated_at' => '2026-12-03 09:12:51',
        'min_access_level' => 1,
        'participation_mode' => 'explorer',
    ];

    private const ELIGIBILITY_RULES = [
        [
            'name' => 'Client nou eligibil Salt Bank, minimum 18 ani',
            'conditions_text' => 'Am minimum 18 ani, sunt client nou eligibil Salt Bank și deschid contul principal în lei, conform regulamentului campaniei.',
            'geography' => null,
            'country_code' => null,
            'visibility' => 'all',
            'check_method' => 'user_attestation',
            'status' => 'active',
            'version' => 1,
            'criterion_code' => null,
            'criterion_params' => null,
            'created_at' => '2026-12-03 09:12:51',
            'updated_at' => '2026-12-03 09:12:51',
        ],
    ];

    private const MISSIONS = [
        [
            'title' => 'Salt Bank – Explorator',
            'description' => 'Consultă regulamentul campaniei din secțiunea Resurse.',
            'required_action' => null,
            'verification_method' => 'user_declaration',
            'xp_points' => 0,
            'deadline_on' => null,
            'deadline_anchor' => null,
            'deadline_after_days' => null,
            'position' => 1,
            'assign_on_accept' => 1,
            'is_required' => 1,
            'status' => 'active',
            'version' => 3,
            'created_at' => '2026-12-03 09:12:51',
            'updated_at' => '2026-12-03 09:14:59',
            'anchor_step' => null,
            'steps' => [
                [
                    'position' => 1,
                    'title' => 'Solicită unui prieten un cod de recomandare Salt Bank.',
                    'description' => 'Consultă regulamentul campaniei din secțiunea Resurse.',
                    'instructions' => null,
                    'required_action' => null,
                    'deadline_on' => null,
                    'deadline_anchor' => null,
                    'deadline_after_days' => null,
                    'xp_points' => 0,
                    'verification_method' => 'user_declaration',
                    'confirms_receipt' => 0,
                    'status' => 'active',
                    'created_at' => '2026-12-03 09:12:51',
                    'updated_at' => '2026-12-03 09:14:59',
                    'anchor_step' => null,
                ],
                [
                    'position' => 2,
                    'title' => 'Deschide contul Salt Bank folosind codul primit.',
                    'description' => 'Consultă regulamentul campaniei din secțiunea Resurse.',
                    'instructions' => null,
                    'required_action' => 'Bifează acest pas în ziua deschiderii contului.',
                    'deadline_on' => '2026-12-31',
                    'deadline_anchor' => null,
                    'deadline_after_days' => null,
                    'xp_points' => 0,
                    'verification_method' => 'user_declaration',
                    'confirms_receipt' => 0,
                    'status' => 'active',
                    'created_at' => '2026-12-03 09:12:51',
                    'updated_at' => '2026-12-03 09:14:59',
                    'anchor_step' => null,
                ],
                [
                    'position' => 3,
                    'title' => 'Efectuează cumpărături eligibile de peste 300 lei în primele 30 de zile.',
                    'description' => 'Consultă regulamentul campaniei din secțiunea Resurse.',
                    'instructions' => null,
                    'required_action' => null,
                    'deadline_on' => null,
                    'deadline_anchor' => 'step_checked',
                    'deadline_after_days' => 30,
                    'xp_points' => 0,
                    'verification_method' => 'user_declaration',
                    'confirms_receipt' => 0,
                    'status' => 'active',
                    'created_at' => '2026-12-03 09:12:51',
                    'updated_at' => '2026-12-03 09:14:59',
                    'anchor_step' => [
                        'mission_position' => 1,
                        'step_position' => 2,
                    ],
                ],
                [
                    'position' => 4,
                    'title' => 'Încasează recompensa de 100 lei.',
                    'description' => 'Consultă regulamentul campaniei din secțiunea Resurse.',
                    'instructions' => null,
                    'required_action' => null,
                    'deadline_on' => null,
                    'deadline_anchor' => null,
                    'deadline_after_days' => null,
                    'xp_points' => 0,
                    'verification_method' => 'user_declaration',
                    'confirms_receipt' => 1,
                    'status' => 'active',
                    'created_at' => '2026-12-03 09:12:51',
                    'updated_at' => '2026-12-03 09:14:59',
                    'anchor_step' => null,
                ],
            ],
        ],
    ];

    private const RESOURCE = [
        'title' => 'Salt Bank – Regulamentul campaniei – Decembrie 2026 (versiunea 32)',
        'published_at' => '2026-12-03 09:12:51',
        'sha256' => '300ee6dfd7431b6fac2a2fe8e11678620f914dfa435be5065426b27452f48749',
    ];

    public function run(): void
    {
        $createdResourcePath = null;

        try {
            Model::withoutEvents(function () use (&$createdResourcePath): void {
                DB::transaction(function () use (&$createdResourcePath): void {
                    $category = Category::firstOrCreate(
                        ['slug' => self::CATEGORY['slug']],
                        Arr::except(self::CATEGORY, ['slug']),
                    );
                    $category = Category::lockForUpdate()->findOrFail($category->id);

                    $existing = Opportunity::where('provider', self::OPPORTUNITY['provider'])
                        ->where('starts_at', self::OPPORTUNITY['starts_at'])
                        ->where(fn (Builder $query) => $query
                            ->where('title', self::OPPORTUNITY['title'])
                            ->orWhere('source_url', self::OPPORTUNITY['source_url']))
                        ->lockForUpdate()->get(['id', 'category_id']);

                    if ($existing->count() > 1) {
                        throw new RuntimeException('Există mai multe oportunități pentru campania Salt Bank Decembrie 2026.');
                    }

                    if ($existing->isNotEmpty()) {
                        if ($existing->first()->category_id !== $category->id) {
                            throw new RuntimeException('Campania existentă aparține unei alte categorii; importul nu a modificat-o.');
                        }

                        $this->command?->info('Campania Salt Bank Decembrie 2026 există deja; datele existente au fost păstrate.');

                        return;
                    }

                    if ($category->status !== 'active' || $category->visibility !== 'all') {
                        throw new RuntimeException('Categoria Oportunitati Bancare trebuie să fie activă și vizibilă tuturor.');
                    }

                    $admin = User::where('role', 'super_admin')->where('status', 'active')->oldest('id')->first(['id']);
                    if ($admin === null) {
                        throw new RuntimeException('Importul necesită un cont SUPER ADMIN activ pentru autorul oportunității.');
                    }

                    $opportunity = $category->opportunities()->create(self::OPPORTUNITY + [
                        'created_by' => $admin->id,
                        'updated_by' => $admin->id,
                    ]);

                    foreach (self::ELIGIBILITY_RULES as $rule) {
                        $opportunity->rules()->create($rule + ['category_id' => $category->id]);
                    }

                    $stepIds = [];
                    foreach (self::MISSIONS as $definition) {
                        $mission = $opportunity->templates()->create(
                            Arr::except($definition, ['anchor_step', 'steps']) + [
                                'anchor_step_id' => $this->anchorId($definition['anchor_step'], $stepIds),
                            ],
                        );

                        foreach ($definition['steps'] as $stepDefinition) {
                            $step = $mission->steps()->create(Arr::except($stepDefinition, ['anchor_step']) + [
                                'anchor_step_id' => $this->anchorId($stepDefinition['anchor_step'], $stepIds),
                            ]);
                            $stepIds[$definition['position'].':'.$stepDefinition['position']] = $step->id;
                        }
                    }

                    $this->importResource($createdResourcePath);
                });
            });
        } catch (Throwable $exception) {
            if ($createdResourcePath !== null && Storage::disk('local')->exists($createdResourcePath)) {
                if (! Storage::disk('local')->delete($createdResourcePath)) {
                    throw new RuntimeException('Fișierul nou creat pentru importul anulat nu a putut fi eliminat.', 0, $exception);
                }
            }

            throw $exception;
        }
    }

    /**
     * @param  array{mission_position: int, step_position: int}|null  $anchor
     * @param  array<string, int>  $stepIds
     */
    private function anchorId(?array $anchor, array $stepIds): ?int
    {
        if ($anchor === null) {
            return null;
        }

        $key = $anchor['mission_position'].':'.$anchor['step_position'];
        if (! isset($stepIds[$key])) {
            throw new RuntimeException('Pasul de referință al campaniei Salt Bank Decembrie 2026 lipsește.');
        }

        return $stepIds[$key];
    }

    private function importResource(?string &$createdResourcePath): void
    {
        $contents = file_get_contents(database_path('seeders/SaltBankDecember2026.pdf'));
        if ($contents === false || ! hash_equals(self::RESOURCE['sha256'], hash('sha256', $contents))) {
            throw new RuntimeException('Regulamentul inclus nu corespunde copiei originale din LOCAL.');
        }

        $documents = ResourceDocument::where('title', self::RESOURCE['title'])->lockForUpdate()->get();
        if ($documents->count() > 1) {
            throw new RuntimeException('Există mai multe copii ale regulamentului Salt Bank Decembrie 2026.');
        }

        $disk = Storage::disk('local');
        if ($document = $documents->first()) {
            if (! $disk->exists($document->file_path)
                || ! hash_equals(self::RESOURCE['sha256'], hash('sha256', $disk->get($document->file_path)))
                || $document->getRawOriginal('published_at') !== self::RESOURCE['published_at']) {
                throw new RuntimeException('Regulamentul existent diferă de copia originală din LOCAL.');
            }

            return;
        }

        $document = new ResourceDocument;
        $document->id = $document->newUniqueId();
        $path = 'resources/'.$document->id.'.pdf';
        if ($disk->exists($path)) {
            throw new RuntimeException('Calea noului regulament este deja ocupată.');
        }

        $createdResourcePath = $path;
        if (! $disk->put($path, $contents)) {
            throw new RuntimeException('Regulamentul Salt Bank Decembrie 2026 nu a putut fi copiat.');
        }

        $document->fill(Arr::except(self::RESOURCE, ['sha256']) + ['file_path' => $path])->save();
    }
}
