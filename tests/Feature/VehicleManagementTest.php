<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VehicleManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_create_update_and_isolate_vehicle_records(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        $other = DB::table('companies')->insertGetId(['name' => 'Firma B']);
        $foreign = DB::table('vehicles')->insertGetId(['company_id' => $other, 'plate' => '06ZZ999']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id, 'is_owner' => true]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Araç']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        foreach (['vehicles.view', 'vehicles.create', 'vehicles.update'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $this->actingAs($user);
        $index = route('vehicles.index', $company);
        $store = route('vehicles.store', $company);
        $data = ['plate' => '54AB123', 'brand' => 'Ford', 'model' => 'Transit', 'current_km' => 120000,
            'maintenance_due' => '2027-01-15', 'inspection_due' => '2027-06-01', 'max_volume_liters' => '4200', 'max_weight_kg' => '1200', 'working_days' => [1, 2, 3, 4, 5], 'working_start' => '08:00', 'working_end' => '18:00', 'active' => 1];

        $this->get($index)->assertOk()->assertSee('Henüz araç kaydı yok.');
        $this->postJson($store, array_replace($data, ['plate' => 'yanlış']))->assertUnprocessable()->assertJsonValidationErrors('plate');
        $this->post($store, $data)->assertRedirect($index);
        $vehicle = (int) DB::table('vehicles')->where('company_id', $company)->value('id');
        $this->assertDatabaseHas('vehicles', ['id' => $vehicle, 'plate' => '54AB123', 'brand' => 'Ford', 'working_days' => '[1,2,3,4,5]', 'working_start' => '08:00', 'working_end' => '18:00', 'active' => true]);
        $this->get($index)->assertOk()->assertSee('54AB123')->assertSee('Ford Transit')->assertSee('4200 L');
        $this->postJson($store, $data)->assertUnprocessable()->assertJsonValidationErrors('plate');
        $this->get(route('vehicles.edit', [$company, $vehicle]))->assertOk()->assertSee('Ford');
        $this->patch(route('vehicles.update', [$company, $vehicle]), array_replace($data, ['model' => 'Custom', 'active' => 0]))->assertRedirect($index);
        $this->assertDatabaseHas('vehicles', ['id' => $vehicle, 'model' => 'Custom', 'active' => false]);
        $this->get(route('vehicles.index', $other))->assertNotFound();
        $this->get(route('vehicles.edit', [$company, $foreign]))->assertNotFound();

        $this->assertDatabaseCount('vehicles', 2);
    }
}
