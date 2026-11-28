<?php

namespace App\Http\Requests\Admin;

use App\Services\NotificationTarget;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class StoreNotificationCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return config('notifications.enabled') && $this->user()?->isSuperAdmin() && $this->user()?->hasVerifiedEmail();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'request_key' => ['required', 'uuid'],
            'push_requested' => ['sometimes', 'boolean'],
            'preview_version' => [$this->route('campaign') ? 'required' : 'sometimes', 'integer', 'min:0'],
            'title' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:1000'],
            'category' => ['required', Rule::in(['announcement', 'system'])],
            'internal_link' => ['nullable', 'string', 'max:200'],
            'audience' => ['required', Rule::in(['individual', 'selected', 'plan', 'all'])],
            'user_ids' => ['exclude_unless:audience,individual,selected', 'required', 'array', 'min:1', 'max:100'],
            'user_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->where('role', 'user')->where('status', 'active')->whereNotNull('email_verified_at')],
            'plan_id' => ['exclude_unless:audience,plan', 'required', 'integer', 'exists:plans,id'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $validator->errors()->has('internal_link')) {
                try {
                    app(NotificationTarget::class)->fromPath($this->input('internal_link'));
                } catch (ValidationException $exception) {
                    $validator->errors()->add('internal_link', $exception->errors()['internal_link'][0]);
                }
            }
            if ($this->input('audience') === 'individual' && count((array) $this->input('user_ids', [])) !== 1) {
                $validator->errors()->add('user_ids', 'Selectează un singur destinatar.');
            }
        }];
    }
}
