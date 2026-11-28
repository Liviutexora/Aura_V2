<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectMission;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class NotificationTarget
{
    /** @return array{target_type:?string, target_id:?int} */
    public function fromPath(?string $path): array
    {
        $type = null;
        $id = null;
        if ($path !== null && $path !== '') {
            $type = match ($path) {
                '/dashboard' => 'dashboard', '/projects' => 'projects', '/missions' => 'missions',
                '/opportunities' => 'opportunities', '/subscriptions' => 'subscriptions',
                '/settings' => 'settings', default => null,
            };
            if (preg_match('~\A/(projects|missions)/([1-9][0-9]{0,17})\z~D', $path, $matches)) {
                $type = $matches[1] === 'projects' ? 'project' : 'mission';
                $id = (int) $matches[2];
            }
            if ($type === null) {
                throw ValidationException::withMessages(['internal_link' => 'Folosește o pagină internă USER permisă, fără domeniu sau parametri.']);
            }
        }

        return ['target_type' => $type, 'target_id' => $id];
    }

    public function resolve(User $user, ?string $type, ?int $id): ?string
    {
        if ($type === null) {
            return null;
        }
        if ($type === 'project') {
            if (! Project::where('user_id', $user->id)->whereKey($id)->exists()) {
                return null;
            }

            return route('aura.projects.show', $id);
        }
        if ($type === 'mission') {
            if (! ProjectMission::whereKey($id)->whereHas('project', fn ($query) => $query->where('user_id', $user->id))->exists()) {
                return null;
            }

            return route('aura.missions.show', $id);
        }
        if (! in_array($type, ['dashboard', 'projects', 'missions', 'opportunities', 'subscriptions', 'settings'], true)) {
            return null;
        }

        return route('aura.'.$type);
    }

    public function path(?string $type, ?int $id): string
    {
        return match ($type) {
            'project' => '/projects/'.$id, 'mission' => '/missions/'.$id,
            null => '', default => '/'.$type,
        };
    }
}
