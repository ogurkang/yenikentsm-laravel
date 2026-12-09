<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class PlatformAdminController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizePlatformAdmin($request);

        $companies = DB::table('companies')
            ->leftJoin('company_memberships as membership', function ($join): void {
                $join->on('membership.company_id', '=', 'companies.id')->where('membership.is_owner', true);
            })
            ->leftJoin('users as owner', 'owner.id', '=', 'membership.user_id')
            ->select('companies.id', 'companies.name', 'owner.name as owner_name', 'owner.phone as owner_phone')
            ->orderBy('companies.name')
            ->orderBy('companies.id')
            ->get();

        return view('management.companies', ['companies' => $companies, 'isPlatformAdmin' => true]);
    }

    public function storeCompany(Request $request): RedirectResponse
    {
        $this->authorizePlatformAdmin($request);
        $request->merge(['admin_phone' => $this->normalizePhone((string) $request->input('admin_phone'))]);

        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_phone' => ['required', 'regex:/^5[0-9]{9}$/', 'unique:users,phone'],
            'admin_password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'company_name.required' => 'Firma adı zorunludur.',
            'admin_name.required' => 'Firma yöneticisinin adı zorunludur.',
            'admin_phone.required' => 'Firma yöneticisinin telefonu zorunludur.',
            'admin_phone.regex' => 'Telefon numarası 5 ile başlayan 10 haneli olmalıdır.',
            'admin_phone.unique' => 'Bu telefon numarası zaten kayıtlıdır.',
            'admin_password.min' => 'Parola en az 8 karakter olmalıdır.',
            'admin_password.confirmed' => 'Parola tekrarı eşleşmiyor.',
        ]);

        DB::transaction(function () use ($data): void {
            $admin = User::query()->create([
                'name' => $data['admin_name'],
                'email' => $data['admin_phone'].'@ysdm.local',
                'phone' => $data['admin_phone'],
                'password' => $data['admin_password'],
            ]);
            $company = DB::table('companies')->insertGetId(['name' => $data['company_name']]);
            DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $admin->id, 'active' => true, 'is_owner' => true]);
            $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Firma yöneticisi']);
            DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $admin->id, 'profile_id' => $profile]);

            $permissions = DB::table('profile_permissions')->select('permission')->distinct()->pluck('permission');
            if ($permissions->isEmpty()) {
                $permissions = collect(['management.view']);
            }
            DB::table('profile_permissions')->insert($permissions->map(fn (string $permission): array => ['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant'])->all());
        });

        return to_route('companies.index')->with('status', 'Firma ve firma yöneticisi oluşturuldu.');
    }

    public function account(Request $request): View
    {
        $this->authorizePlatformAdmin($request);

        return view('management.account', ['user' => $request->user()]);
    }

    public function updateAccount(Request $request): RedirectResponse
    {
        $this->authorizePlatformAdmin($request);
        $request->merge(['phone' => $this->normalizePhone((string) $request->input('phone'))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'regex:/^5[0-9]{9}$/', 'unique:users,phone,'.$request->user()->getKey()],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ], [
            'name.required' => 'Ad soyad zorunludur.',
            'phone.regex' => 'Telefon numarası 5 ile başlayan 10 haneli olmalıdır.',
            'phone.unique' => 'Bu telefon numarası zaten kayıtlıdır.',
            'password.min' => 'Yeni parola en az 8 karakter olmalıdır.',
            'password.confirmed' => 'Parola tekrarı eşleşmiyor.',
        ]);

        $user = $request->user();
        $user->name = $data['name'];
        $user->phone = $data['phone'];
        if (filled($data['password'] ?? null)) {
            $user->password = $data['password'];
        }
        $user->save();

        return to_route('platform.account')->with('status', 'Ana yönetici hesabınız güncellendi.');
    }

    private function authorizePlatformAdmin(Request $request): void
    {
        abort_unless($request->user()?->isPlatformAdmin(), 403);
    }

    private function normalizePhone(string $phone): string
    {
        return substr(preg_replace('/[^0-9]/', '', $phone), -10);
    }
}
