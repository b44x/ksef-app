<?php

namespace App\Http\Controllers;

use App\Audit\Audit;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Who can sign in. Only an owner manages this; an accountant gets an account that can look but not change. */
class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $this->ownersOnly($request);

        return Inertia::render('Users', [
            'users' => User::query()->orderBy('name')->get(['id', 'name', 'email', 'role'])->map(fn (User $u): array => $u->only(['id', 'name', 'email', 'role']))->all(),
            'me' => $request->user()?->id,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ownersOnly($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in(['owner', 'accountant'])],
            'password' => ['required', Password::min(10)],
        ]);

        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->role = $data['role'];
        $user->save();
        Audit::record('user.created', Company::current()?->id, $data['email'], ['role' => $data['role']]);

        return back()->with('status', __('The account was created.'));
    }

    public function password(Request $request, User $user): RedirectResponse
    {
        $this->ownersOnly($request);
        $data = $request->validate(['password' => ['required', Password::min(10)]]);
        $user->forceFill(['password' => $data['password']])->save();
        Audit::record('user.password_changed', Company::current()?->id, $user->email);

        return back()->with('status', __('The password was changed.'));
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->ownersOnly($request);
        if ($user->id === $request->user()?->id) {
            return back()->withErrors(['users' => __('You cannot delete your own account.')]);
        }
        if ($user->isOwner() && User::query()->where('role', 'owner')->count() <= 1) {
            return back()->withErrors(['users' => __('There must be at least one owner.')]);
        }
        Audit::record('user.deleted', Company::current()?->id, $user->email);
        $user->delete();

        return back()->with('status', __('Deleted.'));
    }

    private function ownersOnly(Request $request): void
    {
        abort_unless($request->user()?->isOwner() === true, 403);
    }
}
