<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminRoleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminRoleController extends Controller
{
    public function index(Request $request): View
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:255']]);
        $search = trim($data['q'] ?? '');
        $users = User::where('role', 'user')->where('status', 'active')->whereNotNull('email_verified_at')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->orderBy('name')->orderBy('id')->paginate(10)->withQueryString();

        return view('admin.pages.admin-role-select', compact('users', 'search') + $this->layout());
    }

    public function edit(Request $request, User $user): View
    {
        abort_unless(in_array($user->role, ['user', 'admin'], true), 403);

        return view('admin.pages.admin-role-confirm', [
            'target' => $user,
            'assign' => $user->role === 'user',
            ...$this->layout(),
        ]);
    }

    public function store(Request $request, User $user, AdminRoleService $roles): RedirectResponse
    {
        return $this->change($request, $user, $roles, true);
    }

    public function destroy(Request $request, User $user, AdminRoleService $roles): RedirectResponse
    {
        return $this->change($request, $user, $roles, false);
    }

    private function change(Request $request, User $user, AdminRoleService $roles, bool $assign): RedirectResponse
    {
        $data = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'current_password' => ['required', 'string'],
            'role' => ['prohibited'],
            'user_id' => ['prohibited'],
            'auth_version' => ['prohibited'],
        ], [
            'confirmed.required' => 'Confirmă explicit schimbarea rolului.',
            'confirmed.accepted' => 'Confirmă explicit schimbarea rolului.',
            'current_password.required' => 'Introdu parola SUPER ADMIN.',
        ]);
        $roles->change($request->user(), $user, $assign, $data['current_password']);

        return redirect()->route('aura.admin.users')->with('role_status', $assign
            ? 'Rolul ADMIN a fost atribuit. Utilizatorul trebuie să se autentifice din nou.'
            : 'Rolul ADMIN a fost revocat. Contul a revenit la rolul USER.');
    }

    /** @return array<string, mixed> */
    private function layout(): array
    {
        return [
            'demoData' => ['nav' => json_decode(file_get_contents(resource_path('data/admin-demo.json')), true, 512, JSON_THROW_ON_ERROR)['nav']],
            'pageTitle' => 'Administratori',
            'demoPage' => 'users',
            'auraAdminServerRendered' => true,
            'roleManagement' => true,
        ];
    }
}
