<?php

use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\NotificationCampaignController;
use App\Http\Controllers\Admin\ProjectCatalogController;
use App\Http\Controllers\Admin\ProjectOperationsController;
use App\Http\Controllers\Admin\ResourceDocumentController;
use App\Http\Controllers\Admin\SubscriptionAdminController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AuthController;
use App\Services\CatalogEditor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

// Register admin-only anonymous components. Move to AppServiceProvider when replacing demo routes.
Blade::anonymousComponentPath(resource_path('views/admin/components'), 'aura-admin');

$auraAdminDemoPages = [
    'levels', 'xprules', 'achievements', 'transactions', 'commissions', 'payouts',
    'referrals', 'referral-rules', 'conversions', 'links', 'events', 'announcements',
    'messageTemplates', 'plans', 'audit', 'analytics', 'financial-reports', 'activity', 'gamification',
    'progress', 'wallet', 'integrations', 'integration-config', 'roles', 'settings',
];
$auraAdminDemoRoutePattern = implode('|', array_map(static fn (string $page): string => preg_quote($page, '/'), $auraAdminDemoPages));

$loadAuraAdminDemo = static function (string $page, ?string $recordId = null, ?string $mode = null) use ($auraAdminDemoPages) {
    abort_unless(in_array($page, $auraAdminDemoPages, true), 404);
    $demoData = json_decode(file_get_contents(resource_path('data/admin-demo.json')), true, 512, JSON_THROW_ON_ERROR);
    $routeMap = json_decode(file_get_contents(resource_path('data/admin-route-map.json')), true, 512, JSON_THROW_ON_ERROR);
    abort_unless(isset($routeMap[$page]), 404);
    $pageTitle = $demoData['tables'][$page][0] ?? match ($page) {
        'dashboard' => 'Dashboard', 'analytics' => 'Rapoarte & Analize', 'financial-reports' => 'Rapoarte financiare',
        'integrations' => 'Integrări aplicații', 'gamification' => 'Gamification', 'wallet' => 'Comisioane & Wallet',
        'settings' => 'Setări', 'roles' => 'Roluri & permisiuni', default => 'Administrare',
    };
    $tableKey = $page === 'commissions' ? 'transactions' : $page;
    $tableRows = $demoData['fixtures'][$tableKey] ?? [];
    if ($page === 'commissions') {
        $tableRows = array_values(array_filter($tableRows, static fn ($row) => $row['type'] === 'Comision ecosistem'));
    }
    $demoTable = ['columns' => explode(',', $demoData['tables'][$page][1] ?? ''), 'rows' => $tableRows];
    $demoPage = $page.($recordId !== null ? '/'.$recordId : '').($mode !== null ? '/'.$mode : '');
    $record = null;
    if ($recordId !== null && $recordId !== 'create') {
        $recordSource = $page === 'integrations' ? ($demoData['connections'] ?? []) : $tableRows;
        foreach ($recordSource as $candidate) {
            if (($candidate['id'] ?? null) === $recordId) {
                $record = $candidate;
                break;
            }
        }
    }

    return view($recordId === null ? $routeMap[$page] : 'admin.pages.record', compact('demoData', 'demoTable', 'demoPage', 'pageTitle', 'recordId', 'mode', 'record'))
        ->with('auraAdminDemo', true)
        ->with('auraAdminServerRendered', true);
};

Route::get('/admin/login', fn () => redirect()->route('aura.login'))->name('aura.admin.login');
Route::post('/admin/login', [AuthController::class, 'login'])->middleware('throttle:5,1,account-login:')->name('aura.admin.login.store');
Route::get('/admin/forgot-password', fn (AuthController $controller) => $controller->showForgotPassword('admin'))->name('aura.admin.password.request');
Route::post('/admin/forgot-password', fn (Request $request, AuthController $controller) => $controller->sendResetLink($request, 'admin'))->middleware('throttle:3,1,password-request:')->name('aura.admin.password.email');

Route::post('/admin/reset-password', fn (Request $request, AuthController $controller) => $controller->resetPassword($request, 'admin'))
    ->middleware('throttle:3,1,password-update:')->name('aura.admin.password.update');

Route::prefix('admin')->name('aura.admin.')->middleware(['auth', 'active', 'administrator', 'verified:aura.verify-email'])->group(static function (): void {
    Route::get('/', static fn (Request $request) => redirect()->route($request->user()->isSuperAdmin() ? 'aura.admin.dashboard' : 'aura.admin.workspace'))->name('index');
    Route::view('/workspace', 'admin.pages.workspace', ['minimalAdmin' => true, 'pageTitle' => 'Panou Admin'])->name('workspace');
});

Route::prefix('admin')->name('aura.admin.')->middleware(['auth', 'active', 'super_admin', 'verified:aura.verify-email'])->group(static function () use ($auraAdminDemoRoutePattern, $loadAuraAdminDemo) {
    Route::get('/resources', [ResourceDocumentController::class, 'index'])->name('resources');
    Route::post('/resources', [ResourceDocumentController::class, 'store'])->middleware('throttle:10,1')->name('resources.store');
    Route::delete('/resources/{document}', [ResourceDocumentController::class, 'destroy'])->whereUuid('document')->middleware('throttle:10,1')->name('resources.destroy');
    Route::get('/admin-roles', [AdminRoleController::class, 'index'])->name('admin-roles');
    Route::get('/users/{user}/admin-role', [AdminRoleController::class, 'edit'])->whereNumber('user')->name('admin-roles.edit');
    Route::post('/users/{user}/admin-role', [AdminRoleController::class, 'store'])->whereNumber('user')->middleware('throttle:admin-role-change')->name('admin-roles.store');
    Route::delete('/users/{user}/admin-role', [AdminRoleController::class, 'destroy'])->whereNumber('user')->middleware('throttle:admin-role-change')->name('admin-roles.destroy');
    Route::get('/users', [UserController::class, 'index'])->name('users');
    Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
    Route::post('/users/{user}/password', [UserController::class, 'resetPassword'])
        ->middleware('throttle:admin-password-reset')
        ->name('users.password.reset');
    Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
    foreach (array_keys(CatalogEditor::TITLES) as $entity) {
        Route::get($entity, [ProjectCatalogController::class, 'index'])->defaults('entity', $entity)->name($entity);
        Route::get($entity.'/export', [ProjectCatalogController::class, 'export'])->defaults('entity', $entity)->name($entity.'.export');
    }
    foreach (array_keys(CatalogEditor::MODELS) as $entity) {
        Route::get($entity.'/create', [ProjectCatalogController::class, 'form'])->defaults('entity', $entity)->name($entity.'.create');
        Route::post($entity, [ProjectCatalogController::class, 'save'])->defaults('entity', $entity)->name($entity.'.store');
        Route::get($entity.'/{record}/edit', [ProjectCatalogController::class, 'form'])->whereNumber('record')->defaults('entity', $entity)->name($entity.'.edit');
        Route::get($entity.'/{record}', [ProjectCatalogController::class, 'form'])->whereNumber('record')->defaults('entity', $entity)->name($entity.'.show');
        Route::patch($entity.'/{record}', [ProjectCatalogController::class, 'save'])->whereNumber('record')->defaults('entity', $entity)->name($entity.'.update');
    }
    foreach (['opportunities', 'categories', 'eligibility'] as $entity) {
        Route::patch($entity.'/{record}/archive', [ProjectCatalogController::class, 'archive'])->whereNumber('record')->defaults('entity', $entity)->name($entity.'.archive');
    }
    foreach (['projects', 'missions'] as $entity) {
        Route::get($entity.'/create', [ProjectOperationsController::class, 'form'])->defaults('entity', $entity)->name($entity.'.create');
        Route::post($entity, [ProjectOperationsController::class, 'allocate'])->defaults('entity', $entity)->name($entity.'.store');
    }
    Route::get('projects/{project}', [ProjectOperationsController::class, 'project'])->whereNumber('project')->name('projects.show');
    Route::get('missions/{mission}', [ProjectOperationsController::class, 'mission'])->whereNumber('mission')->name('missions.show');
    Route::patch('missions/{mission}', [ProjectOperationsController::class, 'deadline'])->name('missions.update');
    Route::get('verification/{submission}', [ProjectOperationsController::class, 'verification'])->whereNumber('submission')->name('verification.show');
    Route::patch('verification/{submission}', [ProjectOperationsController::class, 'review'])->name('verification.review');
    Route::get('/subscriptions', [SubscriptionAdminController::class, 'subscriptions'])->name('subscriptions');
    Route::get('/plans/catalog', [SubscriptionAdminController::class, 'plans'])->name('plans.catalog');
    Route::get('/plans/create', [SubscriptionAdminController::class, 'form'])->name('plans.create');
    Route::get('/plans/{plan}/edit', [SubscriptionAdminController::class, 'form'])->whereNumber('plan')->name('plans.edit');
    Route::post('/plans', [SubscriptionAdminController::class, 'savePlan'])->name('plans.store');
    Route::patch('/plans/{plan}', [SubscriptionAdminController::class, 'savePlan'])->whereNumber('plan')->name('plans.update');
    Route::get('/subscriptions/periods', [SubscriptionAdminController::class, 'memberships'])->name('subscriptions.periods');
    Route::patch('/subscriptions/periods/{period}/cancel', [SubscriptionAdminController::class, 'cancelScheduled'])
        ->whereNumber('period')->name('subscriptions.periods.cancel');
    Route::get('/subscriptions/history', [SubscriptionAdminController::class, 'events'])->name('subscriptions.history');
    Route::get('/subscriptions/codes', [SubscriptionAdminController::class, 'codes'])->name('subscriptions.codes');
    Route::get('/promo-codes', [SubscriptionAdminController::class, 'codes'])->name('promo-codes');
    Route::post('/users/{user}/memberships', [SubscriptionAdminController::class, 'grant'])->name('subscriptions.grant');
    Route::post('/subscriptions/codes', [SubscriptionAdminController::class, 'issueCode'])->name('subscriptions.codes.store');
    Route::patch('/subscriptions/codes/{promoCode}/revoke', [SubscriptionAdminController::class, 'revokeCode'])
        ->whereNumber('promoCode')->name('subscriptions.codes.revoke');
    Route::delete('/subscriptions/codes/{promoCode}', [SubscriptionAdminController::class, 'deleteCode'])
        ->whereNumber('promoCode')->name('subscriptions.codes.destroy');
    Route::get('/levels', static fn () => $loadAuraAdminDemo('levels'))->name('levels');
    Route::get('/xprules', static fn () => $loadAuraAdminDemo('xprules'))->name('xprules');
    Route::get('/achievements', static fn () => $loadAuraAdminDemo('achievements'))->name('achievements');
    Route::get('/transactions', static fn () => $loadAuraAdminDemo('transactions'))->name('transactions');
    Route::get('/commissions', static fn () => $loadAuraAdminDemo('commissions'))->name('commissions');
    Route::get('/payouts', static fn () => $loadAuraAdminDemo('payouts'))->name('payouts');
    Route::get('/referrals', static fn () => $loadAuraAdminDemo('referrals'))->name('referrals');
    Route::get('/referral-rules', static fn () => $loadAuraAdminDemo('referral-rules'))->name('referral-rules');
    Route::get('/conversions', static fn () => $loadAuraAdminDemo('conversions'))->name('conversions');
    Route::get('/links', static fn () => $loadAuraAdminDemo('links'))->name('links');
    Route::get('/events', static fn () => $loadAuraAdminDemo('events'))->name('events');
    Route::get('/notifications', [NotificationCampaignController::class, 'index'])->name('notifications');
    Route::get('/notifications/create', [NotificationCampaignController::class, 'create'])->name('notifications.create');
    Route::post('/notifications', [NotificationCampaignController::class, 'store'])->middleware('throttle:notification-campaign')->name('notifications.store');
    Route::get('/notifications/{campaign}', [NotificationCampaignController::class, 'show'])->whereUuid('campaign')->name('notifications.show');
    Route::patch('/notifications/{campaign}', [NotificationCampaignController::class, 'update'])->whereUuid('campaign')->middleware('throttle:notification-campaign')->name('notifications.update');
    Route::post('/notifications/{campaign}/preview', [NotificationCampaignController::class, 'preview'])->whereUuid('campaign')->middleware('throttle:notification-campaign')->name('notifications.preview');
    Route::post('/notifications/{campaign}/publish', [NotificationCampaignController::class, 'publish'])->whereUuid('campaign')->middleware('throttle:notification-campaign')->name('notifications.publish');
    Route::post('/notifications/{campaign}/cancel', [NotificationCampaignController::class, 'cancel'])->whereUuid('campaign')->middleware('throttle:notification-campaign')->name('notifications.cancel');
    Route::get('/announcements', static fn () => $loadAuraAdminDemo('announcements'))->name('announcements');
    Route::get('/messageTemplates', static fn () => $loadAuraAdminDemo('messageTemplates'))->name('messageTemplates');
    Route::get('/plans', [SubscriptionAdminController::class, 'index'])->name('plans');
    Route::get('/audit', static fn () => $loadAuraAdminDemo('audit'))->name('audit');
    Route::get('/dashboard', static function () {
        $demoData = json_decode(file_get_contents(resource_path('data/admin-demo.json')), true, 512, JSON_THROW_ON_ERROR);

        return view('admin.pages.dashboard', [
            'auraAdminServerRendered' => true,
            'demoData' => $demoData,
            'demoPage' => 'dashboard',
            'pageTitle' => 'Dashboard',
        ]);
    })->name('dashboard');
    Route::get('/analytics', static fn () => $loadAuraAdminDemo('analytics'))->name('analytics');
    Route::get('/financial-reports', static fn () => $loadAuraAdminDemo('financial-reports'))->name('financial-reports');
    Route::get('/activity', static fn () => $loadAuraAdminDemo('activity'))->name('activity');
    Route::get('/gamification', static fn () => $loadAuraAdminDemo('gamification'))->name('gamification');
    Route::get('/progress', static fn () => $loadAuraAdminDemo('progress'))->name('progress');
    Route::get('/wallet', static fn () => $loadAuraAdminDemo('wallet'))->name('wallet');
    Route::get('/integrations', static fn () => $loadAuraAdminDemo('integrations'))->name('integrations');
    Route::get('/integration-config', static fn () => $loadAuraAdminDemo('integration-config'))->name('integration-config');
    Route::get('/delivery-log', [NotificationCampaignController::class, 'log'])->name('delivery-log');
    Route::get('/roles', static fn () => $loadAuraAdminDemo('roles'))->name('roles');
    Route::get('/settings', static fn () => $loadAuraAdminDemo('settings'))->name('settings');
    Route::get('/{entity}/{recordId}/{mode?}', static fn (string $entity, string $recordId, ?string $mode = null) => $loadAuraAdminDemo($entity, $recordId, $mode))
        ->where('entity', $auraAdminDemoRoutePattern)
        ->where('mode', 'edit')
        ->name('record');
});
