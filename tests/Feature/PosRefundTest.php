<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CollectionAllocations;
use App\Support\CustomerAccount;
use App\Support\Orders;
use App\Support\PosSettlements;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_pos_refunds_require_independent_approval_and_provider_confirmation(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-30 15:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Depo']);
        $bank = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'bank', 'name' => 'Banka']);
        $requester = $this->staff($company, 'Talep', ['request', 'approve']);
        $reviewer = $this->staff($company, 'İnceleme', ['approve', 'confirm']);
        $order = DB::table('orders')->insertGetId(['company_id' => $company, 'customer_id' => $customer,
            'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64), 'status' => 'delivered',
            'channel' => 'phone', 'price_channel' => 'retail', 'total_cents' => 15000,
            'actor_id' => $requester->id, 'actor_name' => $requester->name, 'recorded_at' => '2026-11-29 00:00:00']);
        DB::table('order_deliveries')->insert(['company_id' => $company, 'order_id' => $order, 'warehouse_id' => $warehouse,
            'operation_id' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64), 'delivered_on' => '2026-11-29',
            'net_cents' => 15000, 'gross_cents' => 15000, 'cost' => '0', 'actor_id' => $requester->id,
            'actor_name' => $requester->name, 'recorded_at' => '2026-11-29 00:00:00']);
        $account = app(CustomerAccount::class);
        $treasury = app(Treasury::class);
        $account->collectPos($company, $customer, ['operation_id' => (string) Str::uuid(), 'amount_cents' => 20000,
            'collection_date' => '2026-11-29', 'reference' => 'PAY-1'], $requester, 'T1', $order);
        $receipt = DB::table('customer_pos_receipts')->value('id');
        app(PosSettlements::class)->settle($company, $receipt, [
            'bank_account_id' => $bank, 'settled_on' => '2026-11-30', 'commission_cents' => 525, 'reference' => null,
        ], $requester);

        $page = route('treasury.pos.refunds.index', [$company, $receipt]);
        $request = route('treasury.pos.refunds.store', [$company, $receipt]);
        $form = ['operation' => (string) Str::uuid(), 'reason' => 'Yinelenen kart tahsilatı'];
        $this->actingAs($requester)->get($page)->assertOk()->assertSee('Tam iade talebi oluştur');
        $this->post($request, $form)->assertRedirect($page);
        $this->post($request, $form)->assertRedirect($page);
        $this->postJson($request, array_replace($form, ['operation' => (string) Str::uuid()]))->assertUnprocessable();
        $id = DB::table('pos_refunds')->value('id');
        $decision = route('treasury.pos.refunds.decide', [$company, $receipt, $id]);
        $confirm = route('treasury.pos.refunds.confirm', [$company, $receipt, $id]);
        $confirmation = ['confirmed_on' => '30/11/2026', 'provider_reference' => 'refund-01'];
        $this->postJson($decision, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($reviewer)->postJson($confirm, $confirmation)->assertUnprocessable()->assertJsonValidationErrors('provider_reference');
        $this->post($decision, ['decision' => 'approved'])->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Sağlayıcı teyidi bekliyor');
        $this->assertSame('-5000', (string) $account->summary($company, $customer)['balance']);
        $this->assertSame('19475', (string) $treasury->balance($company, $bank));
        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $reviewer);
        $this->postJson($confirm, $confirmation)->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $treasury->changePeriod($company, '2026-11', 'opened', (string) Str::uuid(), 'İade', $reviewer);
        $this->post($confirm, $confirmation)->assertRedirect($page);
        $this->post($confirm, $confirmation)->assertRedirect($page);
        $this->assertSame('15000', (string) $account->summary($company, $customer)['balance']);
        $this->assertSame('-525', (string) $treasury->balance($company, $bank));
        $this->assertSame('0', app(CollectionAllocations::class)->availableAdvance($company, $customer, '2026-11-30'));
        $this->assertSame(0, (int) app(Orders::class)->withBalance($company, $customer)->where('id', $order)->first()->collected_cents);
        $this->assertDatabaseCount('customer_collection_allocations', 1);
        $this->get($page)->assertOk()->assertSee('İade edildi')->assertSee('REFUND-01');
        $this->get(route('treasury.statement', [$company, $bank]))->assertOk()->assertSee('POS iadesi');
        $this->actingAs($requester)->get(route('customers.account', [$company, $customer]))->assertOk()->assertSee('Tahsilat iade edildi.');

        $account->collectPos($company, $customer, ['operation_id' => (string) Str::uuid(), 'amount_cents' => 1000,
            'collection_date' => '2026-11-30', 'reference' => 'PAY-2'], $requester, 'T1', null);
        $unsettled = DB::table('customer_pos_receipts')->max('id');
        $this->post(route('treasury.pos.refunds.store', [$company, $unsettled]), array_replace($form, ['operation' => (string) Str::uuid()]))->assertRedirect();
        $id = DB::table('pos_refunds')->max('id');
        $this->actingAs($reviewer)->post(route('treasury.pos.refunds.decide', [$company, $unsettled, $id]), ['decision' => 'approved'])->assertRedirect();
        $this->post(route('treasury.pos.refunds.confirm', [$company, $unsettled, $id]), array_replace($confirmation, ['provider_reference' => 'refund-02']))->assertRedirect();
        $this->postJson(route('treasury.pos.settle', [$company, $unsettled]), [
            'bank_account_id' => $bank, 'settled_on' => '30.11.2026', 'commission' => '0',
        ])->assertUnprocessable()->assertJsonValidationErrors('receipt');
        $this->get(route('treasury.pos.index', [$company, 'bekleyen' => 1]))->assertOk()->assertSee('POS kaydı yok.');
        $this->assertSame('-525', (string) $treasury->balance($company, $bank));
    }

    private function staff(int $company, string $name, array $actions): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => $name]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'profile_id' => $profile, 'user_id' => $user->id]);
        foreach (['treasury.view', 'treasury.pos.settle', 'customers.view', 'customers.account.view', ...array_map(fn (string $action): string => 'treasury.pos.refunds.'.$action, $actions)] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
