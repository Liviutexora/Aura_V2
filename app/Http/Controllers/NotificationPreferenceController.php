<?php

namespace App\Http\Controllers;

use App\Http\Requests\NotificationPreferenceRequest;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class NotificationPreferenceController extends Controller
{
    public function update(NotificationPreferenceRequest $request, NotificationService $service): RedirectResponse
    {
        DB::transaction(function () use ($request, $service): void {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $service->preference($request->user())->update($request->validated());
        }, 3);

        return back()->with('notification_status', 'Preferințele de notificare au fost salvate.');
    }
}
