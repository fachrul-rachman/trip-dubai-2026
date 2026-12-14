<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\AdminPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class SessionController
{
    public function show(): Response
    {
        return Inertia::render('admin/login');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', 'max:72'],
        ], [
            'phone.*' => 'Masukkan nomor HP yang valid.',
            'password.*' => 'Masukkan kata sandi yang valid.',
        ]);

        $phone = AdminPhone::normalize($data['phone']);
        $password = $data['password'];

        if ($phone === null || strlen($password) > 72 || str_contains($password, "\0")
            || ! Auth::guard('admin')->attempt(['phone' => $phone, 'password' => $password])) {
            throw ValidationException::withMessages(['phone' => 'Nomor HP atau kata sandi tidak sesuai.']);
        }

        Inertia::clearHistory();

        return redirect()->intended(route('admin.dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return to_route('admin.login');
    }
}
