<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterPushSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isActive() && $this->user()?->hasVerifiedEmail();
    }

    public function rules(): array
    {
        return ['endpoint' => ['required', 'string', 'max:2048'],
            'expirationTime' => ['nullable', 'numeric', 'min:1', 'max:99999999999999'],
            'keys' => ['required', 'array:p256dh,auth'], 'keys.p256dh' => ['required', 'string', 'size:87'],
            'keys.auth' => ['required', 'string', 'size:22']];
    }
}
