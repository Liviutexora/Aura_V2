<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegisterPushSubscriptionRequest;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PushSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PushSubscriptionController extends Controller
{
    public function reconcile(Request $request, PushSubscriptionService $push, NotificationService $notifications): JsonResponse
    {
        $push->requireConfigured();
        $data = $request->validate([
            'binding_id' => ['required', 'uuid'],
            'notification_ids' => ['required', 'array', 'min:1', 'max:50'],
            'notification_ids.*' => ['required', 'uuid', 'distinct'],
        ]);

        return DB::transaction(function () use ($request, $push, $notifications, $data): JsonResponse {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $device = PushSubscription::where('user_id', $user->id)->where('binding_id', $data['binding_id'])->lockForUpdate()->firstOrFail();
            abort_unless($push->currentSession($device, $user, $request->session()->getId()) && $push->eligible($device, $user), 409);
            $preference = $notifications->preference($user);

            return response()->json([
                'binding_id' => $device->binding_id,
                'read_ids' => $user->notifications()->whereIn('id', $data['notification_ids'])->whereNotNull('read_at')->pluck('id')->all(),
                'state_version' => $preference->state_version,
                'unread_count' => $user->unreadNotifications()->count(),
            ]);
        }, 3);
    }

    public function index(Request $request, PushSubscriptionService $service): JsonResponse
    {
        $devices = PushSubscription::where('user_id', $request->user()->id)
            ->orderByRaw("case when status in ('active', 'pending') then 0 else 1 end")->latest('last_seen_at')->limit(30)->get()
            ->map(function (PushSubscription $device) use ($request, $service): array {
                $current = $service->currentSession($device, $request->user(), $request->session()->getId());
                $active = $service->eligible($device, $request->user());
                $pending = $device->status === 'pending' && $device->expires_at->isFuture() && $device->challenge_expires_at?->isFuture();
                $status = $device->status === 'pending' && ! $pending ? 'expired' : $device->status;

                return ['id' => $device->id, 'endpoint_hash' => $device->endpoint_hash, 'status' => $active ? 'active' : ($device->status === 'active' ? 'reauthorization_required' : $status),
                    'key_id' => $device->key_id, 'binding_id' => $current && ($active || $pending) ? $device->binding_id : null,
                    'challenge_expires_at' => $current && $pending ? $device->challenge_expires_at->toIso8601String() : null,
                    'last_seen_at' => $device->last_seen_at->toIso8601String(), 'expires_at' => $device->expires_at->toIso8601String()];
            });

        return response()->json(['enabled' => $service->enabled(), 'devices' => $devices,
            'push_enabled' => (bool) NotificationPreference::where('user_id', $request->user()->id)->value('push_enabled')]);
    }

    public function publicKey(PushSubscriptionService $service): JsonResponse
    {
        $service->requireConfigured();

        return response()->json(['public_key' => config('webpush.vapid.public_key'), 'key_id' => config('webpush.vapid.key_id')]);
    }

    public function store(RegisterPushSubscriptionRequest $request, PushSubscriptionService $service): JsonResponse
    {
        $device = $service->register($request, $request->validated());

        return response()->json(['id' => $device->id, 'binding_id' => $device->binding_id, 'status' => $device->status,
            'challenge_expires_at' => $device->challenge_expires_at?->toIso8601String()], 201);
    }

    public function confirm(Request $request, PushSubscriptionService $service, string $subscription): JsonResponse
    {
        $data = $request->validate(['challenge' => ['required', 'string', 'size:64', 'regex:/\A[0-9a-f]+\z/D'],
            'binding_id' => ['sometimes', 'required', 'uuid']]);
        $service->confirm($request, $subscription, $data['challenge'], $data['binding_id'] ?? null);

        return response()->json(['status' => 'active']);
    }

    public function confirmationContext(Request $request, PushSubscriptionService $service, string $subscription): JsonResponse
    {
        $data = $request->validate(['binding_id' => ['required', 'uuid']]);
        $device = $service->confirmationContext($request, $subscription, $data['binding_id']);

        return response()->json(['status' => $device->status, 'binding_id' => $device->binding_id, 'csrf_token' => $request->session()->token()]);
    }

    public function destroy(Request $request, PushSubscriptionService $service, string $subscription): JsonResponse
    {
        $service->revoke($request->user(), $subscription);

        return response()->json(['status' => 'revoked']);
    }

    public function preferences(Request $request): JsonResponse
    {
        $data = $request->validate(['push_enabled' => ['required', 'boolean']]);
        DB::transaction(function () use ($request, $data): void {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            NotificationPreference::firstOrCreate(['user_id' => $request->user()->id])->update($data);
        }, 3);

        return response()->json($data);
    }
}
