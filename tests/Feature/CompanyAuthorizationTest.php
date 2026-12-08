<?php

namespace Tests\Feature;

use App\Authorization\CompanyAuthorization;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CompanyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $company;

    private int $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        $this->otherCompany = DB::table('companies')->insertGetId(['name' => 'Firma B']);
        DB::table('company_memberships')->insert([
            'company_id' => $this->company,
            'user_id' => $this->user->id,
        ]);

        Route::get('/test/companies/{company}', function (int $company, CompanyAuthorization $authorization) {
            $authorization->authorize(request()->user(), $company, 'returns.approve');

            return response()->noContent();
        })->middleware('auth');
    }

    public function test_grant_and_explicit_denial_are_combined_within_the_company(): void
    {
        $this->assign($this->profile($this->company, 'admin', 'grant'));
        $this->actingAs($this->user)->getJson("/test/companies/{$this->company}")->assertNoContent();

        $this->assign($this->profile($this->company, 'accounting', 'deny'));
        $this->getJson("/test/companies/{$this->company}")
            ->assertForbidden()
            ->assertJsonPath('code', 'permission_explicitly_denied');
    }

    public function test_a_grant_is_unusable_outside_an_active_membership(): void
    {
        $this->assign($this->profile($this->company, 'admin', 'grant'));
        $this->actingAs($this->user)->getJson("/test/companies/{$this->otherCompany}")->assertNotFound();

        DB::table('company_memberships')->where('company_id', $this->company)->update(['active' => false]);
        $this->getJson("/test/companies/{$this->company}")->assertNotFound();
    }

    public function test_the_database_rejects_cross_company_profile_assignments(): void
    {
        $foreignProfile = $this->profile($this->otherCompany, 'admin', 'grant');

        $this->expectException(QueryException::class);
        $this->assign($foreignProfile);
    }

    public function test_an_active_member_without_a_grant_receives_an_explanation(): void
    {
        $this->actingAs($this->user)->getJson("/test/companies/{$this->company}")
            ->assertForbidden()
            ->assertJsonPath('code', 'permission_missing');
    }

    private function profile(int $company, string $role, string $effect): int
    {
        $profile = DB::table('permission_profiles')->insertGetId([
            'company_id' => $company,
            'role' => $role,
            'name' => $role,
        ]);

        DB::table('profile_permissions')->insert([
            'profile_id' => $profile,
            'permission' => 'returns.approve',
            'effect' => $effect,
        ]);

        return $profile;
    }

    private function assign(int $profile): void
    {
        DB::table('company_profile_assignments')->insert([
            'company_id' => $this->company,
            'user_id' => $this->user->id,
            'profile_id' => $profile,
        ]);
    }
}
