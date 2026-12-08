<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CustomerAccount;
use App\Support\Deposits;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CustomerCollectionAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_collection_can_target_one_order_or_apply_to_the_oldest_open_deliveries(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-30 11:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $other = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Başka müşteri', 'type' => 'individual']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Kasa']);
        $user = User::factory()->create();
        $manager = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'accounting', 'name' => 'Cari']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'profile_id' => $profile, 'user_id' => $user->id]);
        foreach (['customers.view', 'customers.account.view', 'customers.collections.create', 'customers.orders.view'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $orderA = $this->order($company, $customer, 25000, $user);
        $orderB = $this->order($company, $customer, 20000, $user);
        $otherOrder = $this->order($company, $other, 50000, $user);
        $saleA = $this->sale($company, $orderA, $warehouse, '2026-11-28', 10000, $user);
        $saleB = $this->sale($company, $orderB, $warehouse, '2026-11-29', 20000, $user);
        $lastSale = $this->sale($company, $orderA, $warehouse, '2026-11-30', 15000, $user);
        $this->sale($company, $otherOrder, $warehouse, '2026-11-28', 50000, $user);
        $package = DB::table('deposit_packages')->insertGetId(['company_id' => $company, 'name' => 'Damacana']);
        $deposits = app(Deposits::class);
        $deposits->issue($company, $customer, $package, (string) Str::uuid(), 1, 2000, '2026-11-28', $cash, $user);
        $return = $deposits->receive($company, $customer, $package, (string) Str::uuid(), $warehouse, 1, '2026-11-28', false, null, $user, $orderA);
        $deposits->decide($company, $customer, $return, 'approved', null, null, $manager, false, '2000', true);

        $current = route('customers.account', [$company, $customer]);
        $collect = route('customers.collections.store', [$company, $customer]);
        $detail = route('customers.orders.show', [$company, $customer, $orderB]);
        $form = ['account_id' => $cash, 'collection_date' => '30.11.2026', 'reference' => 'Elden',
            'collection_operation' => (string) Str::uuid(), 'amount' => '50', 'order_id' => $orderB];
        $this->actingAs($user)->get($detail)->assertOk()->assertSee('Bu sipariş için tahsilat kaydet');
        $this->get(route('customers.account', [$company, $customer, 'order' => $orderB]))->assertOk()->assertSee('value="'.$orderB.'"', false);
        $this->postJson($collect, array_replace($form, ['order_id' => $otherOrder]))->assertUnprocessable()->assertJsonValidationErrors('order_id');
        $this->postJson($collect, array_replace($form, ['collection_date' => '28.11.2026']))->assertUnprocessable()->assertJsonValidationErrors('order_id');
        $this->assertDatabaseCount('customer_collections', 0);

        $this->post($collect, $form)->assertRedirect($current);
        $this->post($collect, $form)->assertRedirect($current);
        $this->postJson($collect, array_replace($form, ['order_id' => $orderA]))->assertUnprocessable()->assertJsonValidationErrors('operation');
        $first = DB::table('customer_collections')->value('id');
        $this->assertDatabaseHas('customer_collection_allocations', ['customer_collection_id' => $first, 'order_delivery_id' => $saleB, 'amount_cents' => 5000]);
        $this->get($detail)->assertOk()->assertSee('Teslim edilen satışın kalan borcu')->assertSee('150,00 TL');

        $this->post($collect, array_replace($form, ['order_id' => null, 'amount' => '205', 'collection_operation' => (string) Str::uuid()]))
            ->assertRedirect($current);
        $second = DB::table('customer_collections')->max('id');
        $this->assertDatabaseHas('customer_collection_allocations', ['customer_collection_id' => $second, 'order_delivery_id' => $saleA, 'amount_cents' => 8000]);
        $this->assertDatabaseHas('customer_collection_allocations', ['customer_collection_id' => $second, 'order_delivery_id' => $saleB, 'amount_cents' => 12500]);
        $this->assertDatabaseMissing('customer_collection_allocations', ['customer_collection_id' => $second, 'order_delivery_id' => $lastSale]);

        $this->post($collect, array_replace($form, ['order_id' => $orderA, 'amount' => '200', 'collection_operation' => (string) Str::uuid()]))
            ->assertRedirect($current);
        $third = DB::table('customer_collections')->max('id');
        $this->assertDatabaseHas('customer_collection_allocations', ['customer_collection_id' => $third, 'order_delivery_id' => $lastSale, 'amount_cents' => 15000]);
        $this->assertDatabaseCount('customer_collection_allocations', 4);
        $this->assertSame('2500', (string) app(CustomerAccount::class)->summary($company, $customer)['advance']);
        $this->assertSame('47500', (string) app(Treasury::class)->balance($company, $cash));
        $this->get($current)->assertOk()->assertSee('Siparişe ayrılmamış tutar')->assertSee('50,00 TL');

        $deposits->issue($company, $customer, $package, (string) Str::uuid(), 1, 1000, '2026-11-29', $cash, $user);
        $return = $deposits->receive($company, $customer, $package, (string) Str::uuid(), $warehouse, 1, '2026-11-30', false, null, $user, $orderA);
        try {
            $deposits->decide($company, $customer, $return, 'approved', null, null, $manager, false, '1000', true);
            $this->fail('The fully paid order accepted a further offset.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('order_id', $exception->errors());
        }
        $this->assertDatabaseHas('deposit_returns', ['id' => $return, 'decision' => null]);
    }

    private function order(int $company, int $customer, int $amount, User $user): int
    {
        return DB::table('orders')->insertGetId([
            'company_id' => $company, 'customer_id' => $customer, 'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64),
            'channel' => 'phone', 'price_channel' => 'retail', 'total_cents' => $amount, 'status' => 'delivered',
            'actor_id' => $user->id, 'actor_name' => $user->name, 'recorded_at' => '2026-11-28 00:00:00',
        ]);
    }

    private function sale(int $company, int $order, int $warehouse, string $date, int $amount, User $user): int
    {
        return DB::table('order_deliveries')->insertGetId([
            'company_id' => $company, 'order_id' => $order, 'warehouse_id' => $warehouse, 'operation_id' => (string) Str::uuid(),
            'request_hash' => str_repeat('0', 64), 'delivered_on' => $date, 'net_cents' => $amount, 'gross_cents' => $amount, 'cost' => '0',
            'actor_id' => $user->id, 'actor_name' => $user->name, 'recorded_at' => $date.' 00:00:00',
        ]);
    }
}
