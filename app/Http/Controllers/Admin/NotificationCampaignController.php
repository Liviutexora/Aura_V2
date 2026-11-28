<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreNotificationCampaignRequest;
use App\Models\NotificationCampaign;
use App\Models\NotificationOutbox;
use App\Models\Plan;
use App\Models\PushDelivery;
use App\Models\User;
use App\Services\NotificationCampaignService;
use App\Services\NotificationTarget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class NotificationCampaignController extends Controller
{
    /** @return array<string,mixed> */
    private function layout(string $page = 'notifications'): array
    {
        abort_unless(config('notifications.enabled'), 404);

        return ['projectAdmin' => true, 'auraAdminServerRendered' => true, 'demoPage' => $page, 'pageTitle' => 'Notificări interne'];
    }

    public function index(): View
    {
        return view('admin.pages.notifications', $this->layout() + [
            'campaigns' => NotificationCampaign::with('creator:id,name')->withCount([
                'recipients as recorded_count' => fn ($query) => $query->where('status', 'recorded'),
                'recipients as read_count' => fn ($query) => $query->whereHas('notification', fn ($query) => $query->whereNotNull('read_at')),
                'recipients as unread_count' => fn ($query) => $query->whereHas('notification', fn ($query) => $query->whereNull('read_at')),
                'recipients as skipped_count' => fn ($query) => $query->where('status', 'skipped'),
                'recipients as failed_count' => fn ($query) => $query->where('status', 'failed'),
            ])->latest()->orderByDesc('id')->paginate(20),
        ]);
    }

    public function create(Request $request): View
    {
        $search = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';
        $users = $search === '' ? collect() : User::where('role', 'user')->where('status', 'active')->whereNotNull('email_verified_at')
            ->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', $search))
            ->orderBy('name')->limit(100)->get(['id', 'name', 'email']);

        return view('admin.pages.notification-form', $this->layout() + [
            'campaign' => null, 'requestKey' => (string) Str::uuid(), 'plans' => Plan::orderBy('name')->get(['id', 'name']),
            'users' => $users, 'search' => $search, 'internalLink' => '',
        ]);
    }

    public function show(Request $request, NotificationCampaign $campaign, NotificationTarget $targets): View
    {
        $search = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';
        $users = User::where('role', 'user')->where('status', 'active')->whereNotNull('email_verified_at')
            ->where(function ($query) use ($search, $campaign): void {
                $query->whereIn('id', $campaign->selector['user_ids'] ?? []);
                if ($search !== '') {
                    $query->orWhere('name', 'like', '%'.$search.'%')->orWhere('email', $search);
                }
            })->orderBy('name')->limit(100)->get(['id', 'name', 'email']);

        return view('admin.pages.notification-form', $this->layout() + compact('campaign', 'users', 'search') + [
            'requestKey' => $campaign->request_key, 'plans' => Plan::orderBy('name')->get(['id', 'name']),
            'internalLink' => $targets->path($campaign->target_type, $campaign->target_id),
        ]);
    }

    public function store(StoreNotificationCampaignRequest $request, NotificationCampaignService $service): RedirectResponse
    {
        $campaign = $service->save($request->user(), $request->validated());

        return redirect()->route('aura.admin.notifications.show', $campaign);
    }

    public function update(StoreNotificationCampaignRequest $request, NotificationCampaign $campaign, NotificationCampaignService $service): RedirectResponse
    {
        $service->save($request->user(), $request->validated(), $campaign);

        return back()->with('status', 'Ciorna a fost salvată. Pregătește din nou destinatarii.');
    }

    public function preview(Request $request, NotificationCampaign $campaign, NotificationCampaignService $service): RedirectResponse
    {
        $service->preview($request->user(), $campaign);

        return back()->with('status', 'Destinatarii se pregătesc în loturi. Reîncarcă previzualizarea pentru starea actuală.');
    }

    public function publish(Request $request, NotificationCampaign $campaign, NotificationCampaignService $service): RedirectResponse
    {
        $data = $request->validate(['confirmed' => ['accepted'], 'preview_version' => ['required', 'integer', 'min:1']]);
        $service->publish($request->user(), $campaign, (int) $data['preview_version']);

        return redirect()->route('aura.admin.notifications')->with('status', 'Trimiterea a fost confirmată. Notificările intră în procesare.');
    }

    public function cancel(Request $request, NotificationCampaign $campaign, NotificationCampaignService $service): RedirectResponse
    {
        $service->cancel($request->user(), $campaign);

        return back()->with('status', 'Campania a fost oprită. Notificările deja înregistrate rămân în inbox.');
    }

    public function log(): View
    {
        return view('admin.pages.delivery-log', $this->layout('delivery-log') + [
            'deliveries' => NotificationOutbox::withCount(['pushDeliveries',
                'pushDeliveries as push_pending_count' => fn ($query) => $query->whereIn('status', ['pending', 'processing']),
                'pushDeliveries as push_accepted_count' => fn ($query) => $query->where('status', 'accepted'),
                'pushDeliveries as push_failed_count' => fn ($query) => $query->where('status', 'failed'),
                'pushDeliveries as push_invalid_count' => fn ($query) => $query->where('status', 'expired'),
                'pushDeliveries as push_skipped_count' => fn ($query) => $query->where('status', 'skipped'),
            ])->with('notification')->latest('id')->paginate(30),
            'pushAttempts' => PushDelivery::latest('id')->limit(30)->get(),
        ]);
    }
}
