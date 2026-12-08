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

class CustomerPosTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_receipt_reduces_customer_debt_and_settlement_credits_bank_once(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-30 15:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Kasa']);
        $bank = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'bank', 'name' => 'Banka']);
        $foreign = DB::table('treasury_accounts')->insertGetId(['company_id' => $other, 'method' => 'bank', 'name' => 'Başka firma bankası']);
        $actor = $this->staff($company, ['customers.view', 'customers.account.view', 'customers.collections.create', 'customers.pos.create', 'customers.orders.view']);
        $operator = $this->staff($company, ['treasury.view', 'treasury.pos.settle']);
        $viewer = $this->staff($company, ['treasury.view']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Depo']);
        $order = DB::table('orders')->insertGetId(['company_id' => $company, 'customer_id' => $customer,
            'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64), 'status' => 'delivered',
            'channel' => 'phone', 'price_channel' => 'retail', 'total_cents' => 50000,
            'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => '2026-11-29 00:00:00']);
        $sale = DB::table('order_deliveries')->insertGetId(['company_id' => $company, 'order_id' => $order, 'warehouse_id' => $warehouse,
            'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64), 'delivered_on' => '2026-11-29',
            'net_cents' => 50000, 'gross_cents' => 50000, 'cost' => '0', 'actor_id' => $actor->id,
            'actor_name' => $actor->name, 'recorded_at' => '2026-11-29 00:00:00']);

        $accountUrl = route('customers.account', [$company, $customer]);
        $post = route('customers.pos.store', [$company, $customer]);
        $index = route('treasury.pos.index', $company);
        $form = ['pos_operation' => (string) Str::uuid(), 'pos_amount' => '200', 'pos_date' => '29/11/2026',
            'pos_order_id' => $order, 'pos_terminal' => 'web-1', 'pos_reference' => 'tx-01'];
        $this->actingAs($actor)->get($accountUrl)->assertOk()->assertSee('POS tahsilatı kaydet');
        $this->postJson($post, array_replace($form, ['pos_order_id' => 9999]))->assertUnprocessable()->assertJsonValidationErrors('order_id');
        $this->assertDatabaseCount('customer_pos_receipts', 0);
        $this->post($post, $form)->assertRedirect($accountUrl);
        $this->post($post, $form)->assertRedirect($accountUrl);
        $this->postJson($post, array_replace($form, ['pos_operation' => (string) Str::uuid(), 'pos_reference' => 'TX-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('pos_reference');
        $receipt = DB::table('customer_pos_receipts')->first();
        $this->assertDatabaseCount('customer_collections', 1);
        $this->assertDatabaseHas('customer_collection_allocations', ['customer_collection_id' => $receipt->customer_collection_id,
            'order_delivery_id' => $sale, 'amount_cents' => 20000]);
        $account = app(CustomerAccount::class);
        $treasury = app(Treasury::class);
        $this->assertSame('30000', (string) $account->summary($company, $customer)['balance']);
        $this->assertSame('0', (string) $treasury->balance($company, $cash));
        $this->assertSame('0', (string) $treasury->balance($company, $bank));
        $this->get($accountUrl)->assertOk()->assertSee('TX-01');

        $settle = route('treasury.pos.settle', [$company, $receipt->id]);
        $data = ['bank_account_id' => $bank, 'settled_on' => '30.11.2026', 'commission' => '5,25', 'reference' => 'BK-001'];
        $this->actingAs($viewer)->get($index)->assertOk()->assertSee('200,00 TL')->assertSee('Bankaya geçiş bekliyor')->assertDontSee('Geçişi kaydet');
        $this->postJson($settle, $data)->assertForbidden();
        $this->actingAs($operator)->postJson($settle, array_replace($data, ['settled_on' => '28.11.2026']))
            ->assertUnprocessable()->assertJsonValidationErrors('settled_on');
        $this->postJson($settle, array_replace($data, ['commission' => '200']))->assertUnprocessable()->assertJsonValidationErrors('commission');
        foreach ([$cash, $foreign] as $invalid) {
            $this->postJson($settle, array_replace($data, ['bank_account_id' => $invalid]))->assertUnprocessable()->assertJsonValidationErrors('bank_account_id');
        }
        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $operator);
        $this->postJson($settle, $data)->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->assertDatabaseCount('pos_settlements', 0);
        $treasury->changePeriod($company, '2026-11', 'opened', (string) Str::uuid(), 'Banka geçişi', $operator);

        $this->post($settle, $data)->assertRedirect($index);
        $this->post($settle, $data)->assertRedirect($index);
        $this->postJson($settle, array_replace($data, ['commission' => '6']))->assertUnprocessable()->assertJsonValidationErrors('receipt');
        $this->assertDatabaseCount('pos_settlements', 1);
        $this->assertDatabaseCount('customer_collections', 1);
        $this->assertSame('19475', (string) $treasury->balance($company, $bank));
        $this->assertSame('30000', (string) $account->summary($company, $customer)['balance']);
        $this->get($index)->assertOk()->assertSee('Bankaya geçti')->assertSee('194,75 TL')->assertSee('5,25 TL')->assertSee('BK-001');
        $this->get(route('treasury.pos.index', [$company, 'bekleyen' => 1]))->assertOk()->assertSee('POS kaydı yok.');
        $this->get(route('treasury.statement', [$company, $bank]))->assertOk()->assertSee('POS banka geçişi')->assertSee('194,75');
    }

    private function staff(int $company, array $permissions): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'accounting', 'name' => 'Cari '.$user->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'profile_id' => $profile, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
