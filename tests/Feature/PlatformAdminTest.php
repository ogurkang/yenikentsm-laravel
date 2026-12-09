<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class PlatformAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_platform_admin_can_create_a_company_and_assign_its_first_admin(): void
    {
        $platformAdmin = User::factory()->create(['phone' => '5551111111', 'is_platform_admin' => true]);

        $response = $this->actingAs($platformAdmin)->post(route('companies.store'), [
            'company_name' => 'Yeni Firma',
            'admin_name' => 'Firma Yöneticisi',
            'admin_phone' => '5552222222',
            'admin_password' => 'StrongPass123!',
            'admin_password_confirmation' => 'StrongPass123!',
        ]);

        $response->assertRedirect(route('companies.index'));
        $this->assertDatabaseHas('companies', ['name' => 'Yeni Firma']);
        $this->assertDatabaseHas('users', ['phone' => '5552222222', 'name' => 'Firma Yöneticisi']);
        $admin = User::query()->where('phone', '5552222222')->firstOrFail();
        $this->assertTrue(Hash::check('StrongPass123!', $admin->password));
        $company = DB::table('companies')->where('name', 'Yeni Firma')->first();
        $this->assertDatabaseHas('company_memberships', ['company_id' => $company->id, 'user_id' => $admin->id, 'is_owner' => true]);
        $this->assertDatabaseHas('permission_profiles', ['company_id' => $company->id, 'role' => 'admin']);
        $this->assertDatabaseHas('company_history', ['company_id' => $company->id, 'actor_id' => $platformAdmin->id, 'previous_name' => '—', 'new_name' => 'Yeni Firma']);
        $this->actingAs($platformAdmin)->get(route('management.history', $company->id))->assertOk()->assertSee('Yeni Firma')->assertSee($platformAdmin->name);
    }

    public function test_platform_admin_can_update_their_phone_and_password(): void
    {
        $platformAdmin = User::factory()->create(['phone' => '5553333333', 'is_platform_admin' => true]);

        $this->actingAs($platformAdmin)->put(route('platform.account.update'), [
            'name' => 'Güncel Ana Yönetici',
            'phone' => '5554444444',
            'password' => 'NewStrongPass123!',
            'password_confirmation' => 'NewStrongPass123!',
        ])->assertRedirect(route('platform.account'));

        $platformAdmin->refresh();
        $this->assertSame('Güncel Ana Yönetici', $platformAdmin->name);
        $this->assertSame('5554444444', $platformAdmin->phone);
        $this->assertTrue(Hash::check('NewStrongPass123!', $platformAdmin->password));
    }

    public function test_platform_admin_can_edit_a_company_and_the_change_is_logged(): void
    {
        $platformAdmin = User::factory()->create(['phone' => '5556666666', 'is_platform_admin' => true]);
        $owner = User::factory()->create(['phone' => '5557777777', 'name' => 'Eski Yönetici']);
        $company = DB::table('companies')->insertGetId(['name' => 'Eski Firma']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $owner->id, 'is_owner' => true, 'active' => true]);

        $this->actingAs($platformAdmin)->put(route('companies.update', $company), [
            'name' => 'Yeni Firma Adı',
            'admin_name' => 'Yeni Yönetici',
            'admin_phone' => '5558888888',
            'admin_password' => 'UpdatedPass123!',
            'admin_password_confirmation' => 'UpdatedPass123!',
        ])
            ->assertRedirect(route('companies.index'));

        $this->assertDatabaseHas('companies', ['id' => $company, 'name' => 'Yeni Firma Adı']);
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'name' => 'Yeni Yönetici', 'phone' => '5558888888']);
        $this->assertTrue(Hash::check('UpdatedPass123!', User::query()->findOrFail($owner->id)->password));
        $this->assertDatabaseHas('company_history', ['company_id' => $company, 'actor_id' => $platformAdmin->id, 'previous_name' => 'Eski Firma', 'new_name' => 'Yeni Firma Adı']);
    }

    public function test_regular_user_cannot_access_platform_admin_pages(): void
    {
        $user = User::factory()->create(['phone' => '5555555555']);

        $this->actingAs($user)->get(route('platform.account'))->assertForbidden();
        $this->actingAs($user)->post(route('companies.store'))->assertForbidden();
    }

    public function test_platform_admin_sees_the_company_create_action_and_modal_form(): void
    {
        $platformAdmin = User::factory()->create(['phone' => '5557777777', 'is_platform_admin' => true]);

        $this->actingAs($platformAdmin)->get(route('companies.index'))
            ->assertOk()
            ->assertSee('+ Firma ekle')
            ->assertSee('company-create-modal')
            ->assertSee('Yeni firma ve firma yöneticisi');
    }
}
