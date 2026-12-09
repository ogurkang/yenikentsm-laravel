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
            ->select('companies.id', 'companies.name', 'owner.id as owner_id', 'owner.name as owner_name', 'owner.phone as owner_phone')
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

        $actor = $request->user();
        DB::transaction(function () use ($actor, $data): void {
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
            DB::table('company_history')->insert([
                'company_id' => $company,
                'actor_id' => $actor->getKey(),
                'actor_name' => $actor->name,
                'previous_name' => '—',
                'new_name' => $data['company_name'],
                'recorded_at' => now('UTC'),
            ]);

            $permissions = DB::table('profile_permissions')->select('permission')->distinct()->pluck('permission');
            if ($permissions->isEmpty()) {
                $permissions = collect(['management.view']);
            }
            DB::table('profile_permissions')->insert($permissions->map(fn (string $permission): array => ['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant'])->all());
        });

        return to_route('companies.index')->with('status', 'Firma ve firma yöneticisi oluşturuldu.');
    }

    public function editCompany(Request $request, int $company): View
    {
        $this->authorizePlatformAdmin($request);
        $entry = DB::table('companies')
            ->leftJoin('company_memberships as membership', function ($join): void {
                $join->on('membership.company_id', '=', 'companies.id')->where('membership.is_owner', true);
            })
            ->leftJoin('users as owner', 'owner.id', '=', 'membership.user_id')
            ->where('companies.id', $company)
            ->select('companies.id', 'companies.name', 'owner.id as owner_id', 'owner.name as owner_name', 'owner.phone as owner_phone')
            ->first();
        abort_if($entry === null, 404);

        return view('management.platform-company-edit', ['company' => $entry]);
    }

    public function updateCompany(Request $request, int $company): RedirectResponse
    {
        $this->authorizePlatformAdmin($request);
        $current = DB::table('company_memberships')->where('company_id', $company)->where('is_owner', true)->first(['user_id']);
        abort_if($current === null, 404);
        $request->merge(['admin_phone' => $this->normalizePhone((string) $request->input('admin_phone'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_phone' => ['required', 'regex:/^5[0-9]{9}$/', 'unique:users,phone,'.$current->user_id],
            'admin_password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ], [
            'name.required' => 'Firma adı zorunludur.',
            'admin_name.required' => 'Firma yöneticisinin adı zorunludur.',
            'admin_phone.regex' => 'Telefon numarası 5 ile başlayan 10 haneli olmalıdır.',
            'admin_phone.unique' => 'Bu telefon numarası zaten kayıtlıdır.',
            'admin_password.min' => 'Parola en az 8 karakter olmalıdır.',
            'admin_password.confirmed' => 'Parola tekrarı eşleşmiyor.',
        ]);
        $name = $data['name'];
        $actor = $request->user();

        DB::transaction(function () use ($company, $actor, $name, $data, $current): void {
            $admin = User::query()->findOrFail($current->user_id);
            $admin->name = $data['admin_name'];
            $admin->phone = $data['admin_phone'];
            if (filled($data['admin_password'] ?? null)) {
                $admin->password = $data['admin_password'];
            }
            $admin->save();

            $record = DB::table('companies')->where('id', $company);
            $previousName = $record->lockForUpdate()->value('name');
            abort_if($previousName === null, 404);

            if ($previousName === $name) {
                return;
            }

            $record->update(['name' => $name]);
            DB::table('company_history')->insert([
                'company_id' => $company,
                'actor_id' => $actor->getKey(),
                'actor_name' => $actor->name,
                'previous_name' => $previousName,
                'new_name' => $name,
                'recorded_at' => now('UTC'),
            ]);
        }, attempts: 3);

        return to_route('companies.index')->with('status', 'Firma bilgileri güncellendi.');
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
