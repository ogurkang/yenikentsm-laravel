<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ManagementAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_sign_in_with_a_formatted_phone_and_sign_out(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['phone' => '5551234567']);
        $this->get(route('login'))->assertOk()->assertSee('Telefon numarası');

        $this->post(route('login.store'), ['phone' => '+90 (555) 123-45-67', 'password' => 'password'])
            ->assertRedirect(route('companies.index'));
        $this->assertAuthenticatedAs($user);
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_invalid_credentials_do_not_start_a_session(): void
    {
        User::factory()->create(['phone' => '5551234567']);

        $this->post(route('login.store'), ['phone' => '05551234567', 'password' => 'invalid'])
            ->assertSessionHasErrors('phone');
        $this->assertGuest();
    }

    public function test_dashboard_checks_membership_and_explicit_denial_on_the_real_route(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Örnek Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Diğer Firma']);
        $url = route('management.dashboard', $company);
        $this->get($url)->assertRedirect(route('login'));

        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $this->actingAs($user)->get(route('companies.index'))->assertOk()->assertSee('Örnek Firma')->assertDontSee('Diğer Firma');
        $this->get(route('management.dashboard', $other))->assertNotFound();
        $this->get($url)->assertForbidden();

        $grant = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Yönetim']);
        $deny = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'accounting', 'name' => 'Kısıtlı']);
        DB::table('profile_permissions')->insert([
            ['profile_id' => $grant, 'permission' => 'management.view', 'effect' => 'grant'],
            ['profile_id' => $deny, 'permission' => 'management.view', 'effect' => 'deny'],
        ]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $grant]);
        $this->get($url)->assertOk()->assertSee('Örnek Firma');

        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $deny]);
        $this->get($url)->assertForbidden()->assertSee('açıkça yasaklıyor')->assertSee('yöneticinize bildirin');
    }

    public function test_history_is_readable_with_view_permission_and_a_rename_is_recorded_once(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['name' => 'Örnek Yönetici']);
        $company = DB::table('companies')->insertGetId(['name' => 'Eski Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Diğer Firma']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Yönetim']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => 'management.view', 'effect' => 'grant']);

        $history = route('management.history', $company);
        $rename = route('management.rename', $company);
        $this->actingAs($user)->get($history)->assertOk()->assertSee('Henüz ad değişikliği kaydı yok.');
        $this->get(route('management.history', $other))->assertNotFound();
        $this->patch($rename, ['name' => 'Yeni Firma'])->assertForbidden();
        $this->assertDatabaseCount('company_history', 0);

        DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => 'management.rename', 'effect' => 'grant']);
        $this->patch($rename, ['name' => 'Yeni Firma'])->assertRedirect(route('management.dashboard', $company));
        $this->patch($rename, ['name' => 'Yeni Firma'])->assertRedirect(route('management.dashboard', $company));

        $this->assertDatabaseHas('companies', ['id' => $company, 'name' => 'Yeni Firma']);
        $this->assertDatabaseCount('company_history', 1);
        $this->get($history)->assertOk()->assertSee('Örnek Yönetici')->assertSee('Eski Firma')->assertSee('Yeni Firma');
        $this->delete($history)->assertMethodNotAllowed();
        $data = route('management.history.data', $company);
        $query = ['draw' => 3, 'start' => 0, 'length' => 1, 'search' => ['value' => 'Yeni']];
        $this->getJson($data.'?'.http_build_query($query))
            ->assertOk()
            ->assertJsonPath('draw', 3)
            ->assertJsonPath('recordsTotal', 1)
            ->assertJsonPath('recordsFiltered', 1)
            ->assertJsonPath('data.0.new_name', 'Yeni Firma');
        $query['search']['value'] = '%';
        $this->getJson($data.'?'.http_build_query($query))->assertJsonPath('recordsFiltered', 0);
        $query['length'] = 51;
        $query['order'] = [['column' => 99, 'dir' => 'invalid']];
        $this->getJson($data.'?'.http_build_query($query))
            ->assertUnprocessable()->assertJsonValidationErrors(['length', 'order.0.column', 'order.0.dir']);
        $this->getJson(route('management.history.data', $other))->assertNotFound();
    }
}
