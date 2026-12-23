<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            'panel' => $this->panel($request),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit', $this->panel($request) ? ['panel'=>$this->panel($request)] : []);
    }

    /** Panel is a presentation preference only; it does not authorize admin actions. */
    private function panel(Request $request): ?string
    {
        $user=$request->user();
        $super=$user->hasRole('super-admin');
        return match($request->query('panel')) {
            'cms'=>($super || $user->can('dashboard.view'))?'cms':null,
            'erp'=>($super || $user->can('erp.dashboard.view') || $user->can('erp.attendance-records.view'))?'erp':null,
            'accounting'=>($super || $user->can('erp.finance-dashboard.view'))?'accounting':null,
            'employee'=>\App\Services\Attendance\EmployeeSelfAttendance::eligible($user)?'employee':null,
            default=>null,
        };
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
