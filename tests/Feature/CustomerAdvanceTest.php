<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CollectionAllocations;
use App\Support\CustomerAccount;
use App\Support\Orders;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerAdvanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_advance_offsets_open_sales_without_recording_money_again(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-30 12:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Kasa']);
        $actor = User::factory()->create();
        $viewer = User::factory()->create();
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'accounting', 'name' => 'Cari']);
        $readOnly = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'accounting', 'name' => 'Görüntüleme']);
        foreach ([[$actor, $profile], [$viewer, $readOnly]] as [$user, $profileId]) {
            DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
            DB::table('company_profile_assignments')->insert(['company_id' => $company, 'profile_id' => $profileId, 'user_id' => $user->id]);
            $permissions = ['customers.view', 'customers.account.view', 'customers.orders.view'];
            if ($profileId === $profile) {
                $permissions = [...$permissions, 'customers.advances.apply', 'customers.collections.create'];
            }
            foreach ($permissions as $permission) {
                DB::table('profile_permissions')->insert(['profile_id' => $profileId, 'permission' => $permission, 'effect' => 'grant']);
            }
        }

        $current = route('customers.account', [$company, $customer]);
        $post = route('customers.advances.apply', [$company, $customer]);
        $collect = route('customers.collections.store', [$company, $customer]);
        foreach (['80', '120'] as $amount) {
            $this->actingAs($actor)->post($collect, ['account_id' => $cash, 'amount' => $amount, 'collection_date' => '27.11.2026',
                'collection_operation' => (string) Str::uuid()])->assertRedirect($current);
        }
        $sources = DB::table('customer_collections')->orderBy('id')->pluck('id');
        $sales = [];
        foreach ([['2026-11-28', 10000], ['2026-11-29', 14000]] as [$date, $amount]) {
            $order = DB::table('orders')->insertGetId(['company_id' => $company, 'customer_id' => $customer,
                'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64), 'status' => 'delivered',
                'channel' => 'phone', 'price_channel' => 'retail', 'total_cents' => $amount,
                'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => $date.' 00:00:00']);
            $sale = DB::table('order_deliveries')->insertGetId(['company_id' => $company, 'order_id' => $order, 'warehouse_id' => $warehouse,
                'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64), 'delivered_on' => $date, 'net_cents' => $amount,
                'gross_cents' => $amount, 'cost' => '0', 'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => $date.' 00:00:00']);
            $sales[] = ['order' => $order, 'sale' => $sale];
        }

        $form = ['advance_operation' => (string) Str::uuid(), 'advance_amount' => '110', 'advance_date' => '30/11/2026',
            'advance_order_id' => $sales[1]['order']];
        $this->actingAs($viewer)->get($current)->assertOk()->assertDontSee('Avansı satışa mahsup et');
        $this->postJson($post, $form)->assertForbidden();
        $this->actingAs($actor)->get($current)->assertOk()->assertSee('Avansı satışa mahsup et')->assertSee('200,00 TL');
        $this->postJson($post, array_replace($form, ['advance_order_id' => 9999]))->assertUnprocessable()->assertJsonValidationErrors('advance_order_id');
        $this->postJson($post, array_replace($form, ['advance_amount' => '145']))->assertUnprocessable()->assertJsonValidationErrors('advance_amount');
        $this->postJson($post, array_replace($form, ['advance_date' => '27.11.2026']))->assertUnprocessable()->assertJsonValidationErrors('advance_amount');

        $treasury = app(Treasury::class);
        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $actor);
        $this->postJson($post, $form)->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->assertDatabaseCount('customer_advance_applications', 0);
        $treasury->changePeriod($company, '2026-11', 'opened', (string) Str::uuid(), 'Mahsup gerekli', $actor);

        $this->post($post, $form)->assertRedirect($current);
        $this->post($post, $form)->assertRedirect($current);
        $this->assertDatabaseCount('customer_advance_applications', 1);
        $this->assertDatabaseHas('customer_advance_allocations', ['customer_collection_id' => $sources[0], 'order_delivery_id' => $sales[1]['sale'], 'amount_cents' => 8000]);
        $this->assertDatabaseHas('customer_advance_allocations', ['customer_collection_id' => $sources[1], 'order_delivery_id' => $sales[1]['sale'], 'amount_cents' => 3000]);
        $fifo = array_replace($form, ['advance_operation' => (string) Str::uuid(), 'advance_order_id' => null, 'advance_amount' => '75']);
        $this->post($post, $fifo)->assertRedirect($current);
        $this->assertDatabaseHas('customer_advance_allocations', ['customer_collection_id' => $sources[1], 'order_delivery_id' => $sales[0]['sale'], 'amount_cents' => 7500]);
        $this->postJson($post, array_replace($fifo, ['advance_operation' => (string) Str::uuid(), 'advance_amount' => '16']))
            ->assertUnprocessable()->assertJsonValidationErrors('advance_amount');

        $this->assertSame('1500', app(CollectionAllocations::class)->availableAdvance($company, $customer, '2026-11-30'));
        $this->assertSame('4000', (string) app(CustomerAccount::class)->summary($company, $customer)['balance']);
        $this->assertSame('20000', (string) $treasury->balance($company, $cash));
        $this->assertDatabaseCount('customer_collections', 2);
        $this->get($current)->assertOk()->assertSee('Tahsilat avansı mahsubu')->assertSee('15,00 TL')->assertSee('75,00 TL');
        $orders = app(Orders::class);
        $this->assertSame(7500, (int) $orders->withBalance($company, $customer)->where('id', $sales[0]['order'])->first()->collected_cents);

        $this->post($collect, ['account_id' => $cash, 'amount' => '30', 'collection_date' => '30.11.2026',
            'collection_operation' => (string) Str::uuid()])->assertRedirect($current);
        $this->assertDatabaseHas('customer_collection_allocations', ['order_delivery_id' => $sales[0]['sale'], 'amount_cents' => 2500]);
        $this->assertDatabaseHas('customer_collection_allocations', ['order_delivery_id' => $sales[1]['sale'], 'amount_cents' => 500]);
    }
}
