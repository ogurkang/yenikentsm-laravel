<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SessionController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $request->merge(['phone' => preg_replace('/[\s()+-]/', '', (string) $request->string('phone'))]);
        $credentials = $request->validate([
            'phone' => ['required', 'regex:/^5[0-9]{9}$|^(?:90|0)5[0-9]{9}$/'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $credentials['phone'] = substr($credentials['phone'], -10);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['phone' => 'Telefon numarası veya parola hatalı.']);
        }

        $request->session()->regenerate();

        if (! $request->user()->isPlatformAdmin()) {
            $companyId = DB::table('company_memberships')
                ->where('user_id', $request->user()->getKey())
                ->where('active', true)
                ->value('company_id');

            if ($companyId !== null && DB::table('company_memberships')->where('user_id', $request->user()->getKey())->where('active', true)->count() === 1) {
                return redirect()->route('management.dashboard', $companyId);
            }
        }

        return redirect()->intended(route('companies.index'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
