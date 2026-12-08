<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SubscriptionManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_create_and_generate_idempotent_subscription_orders(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri A', 'type' => 'individual', 'active' => true]);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi A', 'active' => true]);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Su 19 L', 'vat_rate' => 10, 'active' => true]);
        DB::table('product_prices')->insert(['company_id' => $company, 'product_id' => $product, 'actor_id' => $manager->id, 'actor_name' => $manager->name, 'price_type' => 'retail', 'amount' => 100, 'effective_at' => '2026-12-01 00:00:00']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $manager->id, 'is_owner' => true, 'active' => true]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Yönetici']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $manager->id, 'profile_id' => $profile]);
        foreach (['customers.orders.view', 'customers.orders.create', 'customers.orders.update'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $this->actingAs($manager);
        $index = route('customers.subscriptions.index', [$company, $customer]);
        $data = [
            'name' => 'Haftalık su', 'frequency' => 'weekly', 'start_date' => '2026-12-05', 'next_order_date' => '2026-12-05',
            'pricing_mode' => 'fixed', 'fixed_prices' => [$product => '80.00'], 'channel' => 'phone', 'price_channel' => 'retail', 'delivery_type' => null,
            'items' => [$product => 2],
        ];
        $this->get($index)->assertOk()->assertSee('Henüz abonelik yok.');
        $this->post(route('customers.subscriptions.store', [$company, $customer]), $data)->assertRedirect($index);
        $subscription = (int) DB::table('subscriptions')->value('id');
        $this->assertDatabaseHas('subscription_items', ['subscription_id' => $subscription, 'product_id' => $product, 'quantity' => 2]);
        $this->get($index)->assertOk()->assertSee('Haftalık su')->assertSee('Haftalık');

        $this->artisan('subscriptions:generate-orders', ['--date' => '2026-12-05'])->assertSuccessful()->expectsOutput('1 abonelik siparişi üretildi.');
        $this->assertDatabaseCount('subscription_occurrences', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('order_lines', ['order_id' => 1, 'gross_cents' => 17600]);
        $this->artisan('subscriptions:generate-orders', ['--date' => '2026-12-05'])->assertSuccessful()->expectsOutput('0 abonelik siparişi üretildi.');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription, 'next_order_date' => '2026-12-12', 'status' => 'active']);
        $this->post(route('customers.subscriptions.cancel', [$company, $customer, $subscription]))->assertRedirect($index);
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription, 'status' => 'cancelled']);
    }
}
