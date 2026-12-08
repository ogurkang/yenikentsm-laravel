<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CustomerAccount;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SplitCustomerCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_split_collection_is_counted_once_and_keeps_each_account_share(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-30 14:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Merkez kasa']);
        $bank = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'bank', 'name' => 'Banka hesabı']);
        $foreign = DB::table('treasury_accounts')->insertGetId(['company_id' => $other, 'method' => 'bank', 'name' => 'Başka banka']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Depo']);
        $actor = User::factory()->create();
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'accounting', 'name' => 'Cari']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $actor->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'profile_id' => $profile, 'user_id' => $actor->id]);
        foreach (['customers.view', 'customers.account.view', 'customers.collections.create', 'customers.orders.view'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $customerUrl = route('customers.account', [$company, $customer]);
        $post = route('customers.collections.store', [$company, $customer]);
        $treasury = app(Treasury::class);
        $single = ['account_id' => $cash, 'amount' => '25', 'collection_date' => '28.11.2026', 'collection_operation' => (string) Str::uuid(), 'payments' => [['account_id' => '', 'amount' => '']]];
        $this->actingAs($actor)->post($post, $single)->assertRedirect($customerUrl);
        $order = DB::table('orders')->insertGetId(['company_id' => $company, 'customer_id' => $customer,
            'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64), 'status' => 'delivered',
            'channel' => 'phone', 'price_channel' => 'retail', 'total_cents' => 20000,
            'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => '2026-11-29 00:00:00']);
        $sale = DB::table('order_deliveries')->insertGetId(['company_id' => $company, 'order_id' => $order, 'warehouse_id' => $warehouse,
            'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64), 'delivered_on' => '2026-11-29',
            'net_cents' => 20000, 'gross_cents' => 20000, 'cost' => '0', 'actor_id' => $actor->id,
            'actor_name' => $actor->name, 'recorded_at' => '2026-11-29 00:00:00']);
        $treasury->recordMovement($company, ['account_id' => $bank, 'destination_id' => null, 'operation' => (string) Str::uuid(),
            'kind' => 'opening', 'amount_cents' => 0, 'movement_date' => '2026-11-30', 'note' => 'Banka açılışı'], $actor);
        $form = ['account_id' => $cash, 'amount' => '120,40', 'collection_date' => '30/11/2026', 'reference' => 'Karma',
            'collection_operation' => (string) Str::uuid(), 'order_id' => $order, 'payments' => [['account_id' => $bank, 'amount' => '80,10']]];
        $this->get($customerUrl)->assertOk()->assertSee('Ödemeyi birden fazla hesaba böl');
        $this->postJson($post, array_replace($form, ['payments' => [['account_id' => $bank]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('payments.0.amount');
        $this->postJson($post, array_replace($form, ['payments' => [['account_id' => $cash, 'amount' => '80,10']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('payments');
        $this->postJson($post, array_replace($form, ['payments' => [['account_id' => $foreign, 'amount' => '80,10']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->postJson($post, array_replace($form, ['collection_date' => '29.11.2026']))->assertUnprocessable()
            ->assertJsonValidationErrors('movement_date');
        $this->postJson($post, array_replace($form, ['order_id' => 9999]))->assertUnprocessable()->assertJsonValidationErrors('order_id');
        $this->assertDatabaseCount('customer_collections', 1);
        $this->assertDatabaseCount('customer_collection_payments', 0);
        $this->assertSame('2500', (string) $treasury->balance($company, $cash));
        $this->assertSame('0', (string) $treasury->balance($company, $bank));

        $this->post($post, $form)->assertRedirect($customerUrl);
        $this->post($post, $form)->assertRedirect($customerUrl);
        $this->postJson($post, array_replace($form, ['amount' => '120,50', 'payments' => [['account_id' => $bank, 'amount' => '80,00']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $id = DB::table('customer_collections')->where('operation_id', $form['collection_operation'])->value('id');
        $this->assertDatabaseCount('customer_collections', 2);
        $this->assertDatabaseCount('customer_collection_payments', 2);
        $this->assertDatabaseHas('customer_collections', ['id' => $id, 'amount_cents' => 20050]);
        $this->assertDatabaseHas('customer_collection_allocations', ['customer_collection_id' => $id, 'order_delivery_id' => $sale, 'amount_cents' => 20000]);
        $this->assertSame('14540', (string) $treasury->balance($company, $cash));
        $this->assertSame('8010', (string) $treasury->balance($company, $bank));
        $this->assertSame('2550', (string) app(CustomerAccount::class)->summary($company, $customer)['advance']);
        $this->assertSame(1, $treasury->statement($company, $bank)->where('kind', 'customer_collection')->count());
        $this->get($customerUrl)->assertOk()->assertSee('Birden fazla hesap')->assertSee('120,40 TL')->assertSee('80,10 TL');
    }
}
