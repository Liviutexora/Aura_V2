<?php

namespace App\Http\Controllers;

use App\Services\NotificationService;
use App\Services\NotificationTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request, NotificationService $service): View|JsonResponse
    {
        abort_unless(config('notifications.enabled'), 404);
        $data = $request->validate(['filter' => ['sometimes', 'in:all,unread'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $filter = $data['filter'] ?? 'all';
        $notifications = $request->user()->notifications()->when($filter === 'unread', fn ($query) => $query->whereNull('read_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(20)->withQueryString();
        if ($request->expectsJson()) {
            return response()->json(['html' => view('notifications.list', compact('notifications'))->render()]);
        }

        return view('notifications.index', compact('notifications', 'filter'));
    }

    public function count(Request $request, NotificationService $service): JsonResponse
    {
        abort_unless(config('notifications.enabled'), 404);

        return response()->json($service->state($request->user()));
    }

    public function read(Request $request, NotificationService $service, string $notification): JsonResponse|RedirectResponse
    {
        abort_unless(config('notifications.enabled'), 404);
        $service->markRead($request->user(), $notification);

        return $request->expectsJson() ? response()->json($service->state($request->user())) : back();
    }

    public function readAll(Request $request, NotificationService $service): JsonResponse|RedirectResponse
    {
        abort_unless(config('notifications.enabled'), 404);
        $service->markRead($request->user());

        return $request->expectsJson() ? response()->json($service->state($request->user())) : back();
    }

    public function open(Request $request, NotificationTarget $targets, string $notification): RedirectResponse
    {
        abort_unless(config('notifications.enabled'), 404);
        $message = $request->user()->notifications()->find($notification);
        $url = $message ? $targets->resolve($request->user(), $message->data['target_type'] ?? null, $message->data['target_id'] ?? null) : null;

        return redirect()->to($url ?? route('aura.notifications'));
    }
}
