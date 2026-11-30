<?php

namespace App\Models;

use Database\Factories\ResourceDocumentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ResourceDocument extends Model
{
    /** @use HasFactory<ResourceDocumentFactory> */
    use HasFactory, HasUuids;

    public $timestamps = false;

    protected $fillable = ['title', 'file_path', 'published_at'];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return ['published_at' => 'immutable_datetime'];
    }
}
