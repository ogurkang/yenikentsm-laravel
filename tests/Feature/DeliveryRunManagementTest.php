<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeliveryRunManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_create_and_update_a_run_with_only_distributors(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create();
        $distributor = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        $vehicle = DB::table('vehicles')->insertGetId(['company_id' => $company, 'plate' => '06AB123', 'active' => true]);
        $scheduledVehicle = DB::table('vehicles')->insertGetId(['company_id' => $company, 'plate' => '06AB124', 'active' => true, 'working_days' => json_encode([1]), 'working_start' => '08:00', 'working_end' => '18:00']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual', 'active' => true]);
        $order = DB::table('orders')->insertGetId(['company_id' => $company, 'customer_id' => $customer, 'operation_id' => (string) fake()->uuid(), 'request_hash' => hash('sha256', 'order'), 'status' => 'accepted', 'channel' => 'phone', 'price_channel' => 'retail', 'total_cents' => 1000, 'actor_id' => $manager->id, 'actor_name' => $manager->name, 'recorded_at' => now()]);
        DB::table('orders')->where('id', $order)->update(['delivery_address' => json_encode(['delivery_region' => 'Merkez'])]);
        DB::table('company_memberships')->insert([['company_id' => $company, 'user_id' => $manager->id, 'is_owner' => true], ['company_id' => $company, 'user_id' => $distributor->id, 'is_owner' => false]]);
        $admin = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Yönetici']);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'distributor', 'name' => 'Dağıtıcı']);
        DB::table('company_profile_assignments')->insert([['company_id' => $company, 'user_id' => $manager->id, 'profile_id' => $admin], ['company_id' => $company, 'user_id' => $distributor->id, 'profile_id' => $profile]]);
        foreach (['delivery_runs.view', 'delivery_runs.create', 'delivery_runs.update'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $admin, 'permission' => $permission, 'effect' => 'grant']);
        }
        $this->actingAs($manager);
        $index = route('delivery_runs.index', $company);
        $data = ['vehicle_id' => $vehicle, 'service_date' => '2026-12-05', 'title' => 'Sabah seferi', 'delivery_region' => 'Merkez', 'start_time' => '09:00', 'end_time' => '13:00', 'status' => 'draft', 'distributors' => [$distributor->id], 'availability' => [$distributor->id => ['active' => '1', 'working_days' => [6], 'working_start' => '08:00', 'working_end' => '18:00']], 'orders' => [$order], 'order_sequence' => [$order => 7]];
        $this->get($index)->assertOk();
        $this->postJson(route('delivery_runs.store', $company), array_replace($data, ['end_time' => '08:00']))->assertUnprocessable()->assertJsonPath('errors.end_time.0', 'Bitiş saati başlangıç saatinden sonra olmalı.');
        $this->postJson(route('delivery_runs.store', $company), array_replace($data, ['vehicle_id' => $scheduledVehicle]))->assertUnprocessable()->assertJsonPath('errors.service_date.0', 'Seçilen araç bu gün çalışmıyor.');
        $invalidSequence = $data;
        $invalidSequence['order_sequence'][$order] = 'abc';
        $invalidResponse = $this->postJson(route('delivery_runs.store', $company), $invalidSequence)->assertUnprocessable();
        $this->assertSame('Sipariş sırası tam sayı olmalı.', $invalidResponse->json('errors')['order_sequence.'.$order][0]);
        $invalidSequence['order_sequence'][$order] = 0;
        $invalidResponse = $this->postJson(route('delivery_runs.store', $company), $invalidSequence)->assertUnprocessable();
        $this->assertSame('Sipariş sırası en az 1 olmalı.', $invalidResponse->json('errors')['order_sequence.'.$order][0]);
        $this->post(route('delivery_runs.store', $company), $data)->assertRedirect($index);
        $run = (int) DB::table('delivery_runs')->where('company_id', $company)->value('id');
        $this->assertDatabaseHas('delivery_run_distributors', ['delivery_run_id' => $run, 'user_id' => $distributor->id]);
        $this->assertDatabaseHas('distributor_availabilities', ['company_id' => $company, 'user_id' => $distributor->id, 'active' => true]);
        $this->assertDatabaseHas('delivery_runs', ['id' => $run, 'delivery_region' => 'Merkez']);
        $this->assertDatabaseHas('orders', ['id' => $order, 'delivery_run_id' => $run, 'delivery_sequence' => 7, 'delivery_status' => 'planned']);
        $this->get($index)->assertOk()->assertSee('Sabah seferi')->assertSee($distributor->name);
        $this->patch(route('delivery_runs.update', [$company, $run]), array_replace($data, ['title' => 'Öğleden sonra', 'distributors' => [], 'orders' => []]))->assertRedirect($index);
        $this->assertDatabaseHas('delivery_runs', ['id' => $run, 'title' => 'Öğleden sonra']);
        $this->assertDatabaseMissing('delivery_run_distributors', ['delivery_run_id' => $run]);
        $this->assertDatabaseHas('orders', ['id' => $order, 'delivery_run_id' => null, 'delivery_status' => 'unassigned']);

        DB::table('profile_permissions')->insert([
            ['profile_id' => $profile, 'permission' => 'delivery_runs.distributor.view', 'effect' => 'grant'],
            ['profile_id' => $profile, 'permission' => 'delivery_runs.distributor.update', 'effect' => 'grant'],
        ]);
        DB::table('orders')->where('id', $order)->update(['delivery_run_id' => $run, 'delivery_status' => 'planned']);
        DB::table('delivery_run_distributors')->insert(['delivery_run_id' => $run, 'user_id' => $distributor->id]);
        $this->actingAs($distributor)->get(route('delivery_runs.distributor', $company))->assertOk()->assertSee('Atanmış sefer yok.');
        DB::table('delivery_runs')->where('id', $run)->update(['status' => 'published']);
        $this->actingAs($distributor);
        $this->get(route('delivery_runs.distributor', $company))->assertOk()->assertSee('Müşteri');
        $this->postJson(route('delivery_runs.distributor.order.update', [$company, $order]), ['delivery_status' => 'failed'])->assertUnprocessable()->assertJsonValidationErrors('delivery_failure_reason');
        $this->post(route('delivery_runs.distributor.order.update', [$company, $order]), ['delivery_status' => 'failed', 'delivery_failure_reason' => 'Adreste kimse yok'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order, 'delivery_status' => 'failed', 'delivery_failure_reason' => 'Adreste kimse yok', 'delivery_attempt_actor_id' => $distributor->id]);
        $this->actingAs($manager)->get($index)->assertOk()->assertSee('Teslim edilemeyen siparişler')->assertSee('Adreste kimse yok');

        $this->post(route('delivery_runs.start', [$company, $run]))->assertRedirect($index);
        $this->assertDatabaseHas('delivery_runs', ['id' => $run, 'status' => 'in_progress']);
        DB::table('orders')->where('id', $order)->update(['delivery_status' => 'delivered']);
        $this->post(route('delivery_runs.complete', [$company, $run]))->assertRedirect($index);
        $this->assertDatabaseHas('delivery_runs', ['id' => $run, 'status' => 'completed']);

        $this->assertDatabaseCount('delivery_runs', 1);
    }
}
