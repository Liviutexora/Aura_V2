<?php

namespace Database\Factories;

use App\Models\ResourceDocument;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ResourceDocument> */
class ResourceDocumentFactory extends Factory
{
    public function definition(): array
    {
        $id = (string) Str::uuid();

        return ['id' => $id, 'title' => fake()->sentence(4), 'file_path' => 'resources/'.$id.'.pdf', 'published_at' => now()];
    }
}
