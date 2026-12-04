<?php

namespace App\Http\Controllers;

use App\Services\GuruDashboardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AccountSettingsController extends Controller
{
    public function edit(Request $request, GuruDashboardService $dashboardService): View
    {
        $user = $request->user();
        $guru = $user->guru;
        $capabilities = $guru === null ? [] : $dashboardService->capabilities($guru);
        $requestedWorkspace = $request->string('workspace')->toString();
        $workspace = in_array($requestedWorkspace, ['mapel', 'wali'], true)
            ? $requestedWorkspace
            : (($capabilities['canAccessWaliKelas'] ?? false) && ! ($capabilities['canAccessMapel'] ?? false) ? 'wali' : 'mapel');

        if ($workspace === 'wali' && ! ($capabilities['canAccessWaliKelas'] ?? false)) {
            $workspace = 'mapel';
        }

        if ($workspace === 'mapel' && ! ($capabilities['canAccessMapel'] ?? false) && ($capabilities['canAccessWaliKelas'] ?? false)) {
            $workspace = 'wali';
        }

        return view('account.settings', [
            'user' => $user,
            'guru' => $guru,
            'workspace' => $workspace,
            ...$capabilities,
            'admin' => $user,
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            'current_password.required' => 'Password saat ini wajib diisi.',
            'current_password.current_password' => 'Password saat ini tidak sesuai.',
            'password.required' => 'Password baru wajib diisi.',
            'password.confirmed' => 'Konfirmasi password baru tidak cocok.',
        ], [
            'current_password' => 'password saat ini',
            'password' => 'password baru',
        ]);

        $request->user()->update([
            'password' => $validated['password'],
        ]);

        $workspace = $request->string('workspace')->toString();
        $redirectParameters = $request->user()->role === 'guru' && in_array($workspace, ['mapel', 'wali'], true)
            ? ['workspace' => $workspace]
            : [];

        return to_route('akun.password.edit', $redirectParameters)->with('success', 'Password berhasil diperbarui.');
    }
}
