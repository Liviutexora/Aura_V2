<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NotificationPreferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return config('notifications.enabled') && $this->user()?->isActive() && $this->user()?->hasVerifiedEmail();
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['mission_updates' => ['required', 'boolean'], 'announcements' => ['required', 'boolean']];
    }
}
