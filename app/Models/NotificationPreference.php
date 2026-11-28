<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NotificationPreference extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $attributes = ['mission_updates' => true, 'announcements' => false, 'push_enabled' => false, 'state_version' => 0];

    protected function casts(): array
    {
        return ['mission_updates' => 'boolean', 'announcements' => 'boolean', 'push_enabled' => 'boolean', 'state_version' => 'integer'];
    }
}
