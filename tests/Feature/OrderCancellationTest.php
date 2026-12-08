<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_cancel_pending_quantity_once_and_the_order_total_is_reduced(): void
    {
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'type' => 'individual', 'name' => 'Müşteri']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Su', 'vat_rate' => 20]);
        $manager = $this->staff($company, 'admin');
        $price = DB::table('product_prices')->insertGetId([
            'company_id' => $company, 'product_id' => $product, 'actor_id' => $manager->id, 'actor_name' => $manager->name,
            'price_type' => 'general', 'amount' => 100, 'effective_at' => '2026-12-01 00:00:00',
        ]);
        $order = DB::table('orders')->insertGetId([
            'company_id' => $company, 'customer_id' => $customer, 'operation_id' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'order'), 'status' => 'accepted', 'channel' => 'phone',
            'price_channel' => 'retail', 'total_cents' => 120000, 'actor_id' => $manager->id,
            'actor_name' => $manager->name, 'recorded_at' => '2026-12-01 10:00:00.000000',
        ]);
        $line = DB::table('order_lines')->insertGetId([
            'order_id' => $order, 'product_id' => $product, 'product_price_id' => $price, 'product_name' => 'Su',
            'quantity' => 10, 'net_cents' => 100000, 'vat_rate' => 20, 'gross_cents' => 120000,
        ]);
        $url = route('customers.orders.quantity.cancel', [$company, $customer, $order, $line]);
        $payload = ['operation' => (string) Str::uuid(), 'expected_quantity' => 10, 'quantity' => 3, 'reason' => 'Müşteri talebi'];

        $this->actingAs($manager)->post($url, $payload)->assertRedirect(route('customers.orders.show', [$company, $customer, $order]));
        $this->post($url, $payload)->assertRedirect();
        $this->assertDatabaseHas('order_lines', ['id' => $line, 'quantity' => 7, 'net_cents' => 70000, 'gross_cents' => 84000]);
        $this->assertDatabaseHas('orders', ['id' => $order, 'total_cents' => 84000, 'status' => 'accepted']);
        $this->assertDatabaseCount('order_line_cancellations', 1);
        $this->postJson($url, array_replace($payload, ['operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('line_cancel');
    }

    public function test_cancellation_requires_a_manager_and_is_locked_after_delivery_starts(): void
    {
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'type' => 'individual', 'name' => 'Müşteri']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Su', 'vat_rate' => 20]);
        $manager = $this->staff($company, 'admin');
        $price = DB::table('product_prices')->insertGetId([
            'company_id' => $company, 'product_id' => $product, 'actor_id' => $manager->id, 'actor_name' => $manager->name,
            'price_type' => 'general', 'amount' => 100, 'effective_at' => '2026-12-01 00:00:00',
        ]);
        $accounting = $this->staff($company, 'accounting');
        $order = DB::table('orders')->insertGetId([
            'company_id' => $company, 'customer_id' => $customer, 'operation_id' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'order'), 'status' => 'accepted', 'channel' => 'phone',
            'price_channel' => 'retail', 'total_cents' => 120000, 'actor_id' => $manager->id,
            'actor_name' => $manager->name, 'recorded_at' => '2026-12-01 10:00:00.000000',
        ]);
        $line = DB::table('order_lines')->insertGetId([
            'order_id' => $order, 'product_id' => $product, 'product_price_id' => $price, 'product_name' => 'Su',
            'quantity' => 10, 'net_cents' => 100000, 'vat_rate' => 20, 'gross_cents' => 120000,
        ]);
        $url = route('customers.orders.quantity.cancel', [$company, $customer, $order, $line]);
        $payload = ['operation' => (string) Str::uuid(), 'expected_quantity' => 10, 'quantity' => 3, 'reason' => 'Müşteri talebi'];

        $this->actingAs($accounting)->postJson($url, $payload)->assertForbidden();
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez']);
        DB::table('order_deliveries')->insert([
            'company_id' => $company, 'order_id' => $order, 'warehouse_id' => $warehouse,
            'operation_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'delivery'),
            'delivered_on' => '2026-12-03', 'net_cents' => 1200, 'gross_cents' => 1440, 'cost' => '10',
            'actor_id' => $manager->id, 'actor_name' => $manager->name, 'recorded_at' => '2026-12-03 10:00:00.000000',
        ]);
        $this->actingAs($manager)->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('line_cancel');
        $this->assertDatabaseCount('order_line_cancellations', 0);
    }

    private function staff(int $company, string $role): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => $role, 'name' => $role.' '.$user->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        DB::table('profile_permissions')->insert([
            ['profile_id' => $profile, 'permission' => 'customers.view', 'effect' => 'grant'],
            ['profile_id' => $profile, 'permission' => 'customers.orders.view', 'effect' => 'grant'],
        ]);

        return $user;
    }
}
