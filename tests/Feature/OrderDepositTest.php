<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Deposits;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderDepositTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_apply_an_original_deposit_to_the_linked_order_only_once(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-30 09:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $otherCustomer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Diğer', 'type' => 'individual']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez']);
        $package = DB::table('deposit_packages')->insertGetId(['company_id' => $company, 'name' => 'Damacana']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Kasa']);
        $clerk = $this->staff($company, 'accounting', ['customers.orders.create', 'customers.deposits.receive']);
        $manager = $this->staff($company, 'admin', ['customers.deposits.approve']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Su', 'vat_rate' => 20]);
        $base = ['company_id' => $company, 'product_id' => $product, 'actor_id' => $clerk->id, 'actor_name' => $clerk->name, 'price_type' => 'general'];
        $price = DB::table('product_prices')->insertGetId($base + ['amount' => 150, 'effective_at' => '2026-11-29 00:00:00.000000']);
        $orders = route('customers.orders.index', [$company, $customer]);
        $store = route('customers.orders.store', [$company, $customer]);
        $orderForm = ['operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail',
            'lines' => [['product_id' => (string) $product, 'quantity' => '1'], ['product_id' => '', 'quantity' => '']]];
        $this->actingAs($clerk)->get(route('customers.index', $company))->assertOk()->assertSee($orders);
        $this->get($orders)->assertOk()->assertSee('Sipariş ekle');
        $broken = $orderForm;
        foreach ([
            [['preferred_date' => '31/02/2027'], 'preferred_date'],
            [['preferred_date' => '2026-12-03'], 'preferred_date'],
            [['preferred_start' => '09:00', 'preferred_end' => '11:00'], 'preferred_date'],
            [['preferred_date' => '03/12/2026', 'preferred_start' => '09:00'], 'preferred_end'],
            [['preferred_date' => '03/12/2026', 'preferred_start' => '11:00', 'preferred_end' => '09:00'], 'preferred_end'],
        ] as [$invalid, $field]) {
            $this->postJson($store, $orderForm + $invalid)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $orderForm += ['preferred_date' => '03.12.2026', 'preferred_start' => '09:00', 'preferred_end' => '11:30'];
        $this->postJson($store, $orderForm + ['recipient_phone' => 'telefon'])->assertUnprocessable()->assertJsonValidationErrors('recipient_phone');
        $orderForm += ['recipient_name' => 'Deniz Kaya', 'recipient_phone' => '0555 123 45 67'];
        $broken['lines'][1]['quantity'] = '1';
        $this->postJson($store, $broken)->assertUnprocessable()->assertJsonValidationErrors('lines.1.product_id');
        $this->post($store, $orderForm)->assertRedirect();
        $order = DB::table('orders')->value('id');
        $orderDetail = route('customers.orders.show', [$company, $customer, $order]);
        DB::table('product_prices')->insert($base + ['amount' => 160, 'effective_at' => '2026-11-30 06:00:00.000000']);
        $this->post($store, $orderForm)->assertRedirect($orderDetail);
        $this->get($orderDetail)->assertOk()->assertSee('Deniz Kaya')->assertSee('0555 123 45 67');
        $this->get($orderDetail)->assertSee('03/12/2026')->assertSee('09:00 – 11:30');
        $this->post($store, array_replace($orderForm, ['preferred_date' => '03/12/2026']))->assertRedirect($orderDetail);
        $this->postJson($store, array_replace($orderForm, ['preferred_end' => '12:00']))
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->postJson($store, array_replace($orderForm, ['recipient_name' => 'Başka kişi']))
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('order_lines', ['order_id' => $order, 'product_price_id' => $price, 'net_cents' => 15000, 'gross_cents' => 18000]);
        $this->get($orderDetail)->assertOk()->assertSee('180,00 TL');
        $this->get(route('customers.orders.show', [$company, $otherCustomer, $order]))->assertNotFound();

        $deposits = app(Deposits::class);
        $deposits->issue($company, $customer, $package, (string) Str::uuid(), 1, 10000, '2026-11-28', $cash, $clerk);
        $deposits->issue($company, $customer, $package, (string) Str::uuid(), 1, 12000, '2026-11-29', $cash, $clerk);
        $makeReceipt = fn (): array => ['package_id' => $package, 'quantity' => 1, 'operation' => (string) Str::uuid(),
            'warehouse_id' => $warehouse, 'order_id' => $order, 'condition' => 'intact', 'date' => '30/11/2026'];
        $receive = route('customers.deposits.returns.store', [$company, $customer]);
        $this->postJson(route('customers.deposits.returns.store', [$company, $otherCustomer]), $makeReceipt())
            ->assertUnprocessable()->assertJsonValidationErrors('order_id');
        $receipt = $makeReceipt();
        $this->post($receive, $receipt)->assertRedirect();
        $this->post($receive, $receipt)->assertRedirect();
        $this->assertDatabaseCount('deposit_returns', 1);
        $first = DB::table('deposit_returns')->value('id');
        $review = fn (int $id): string => route('customers.deposits.returns.review', [$company, $customer, $id]);
        $decide = fn (int $id): string => route('customers.deposits.returns.decide', [$company, $customer, $id]);
        $form = ['decision' => 'approved', 'offset' => '1', 'expected_cents' => '10000'];
        $this->postJson($decide($first), $form)->assertForbidden();
        $this->actingAs($manager)->get($review($first))->assertOk()->assertSee('Siparişe mahsup et')->assertSee('100,00 TL');
        $treasury = app(Treasury::class);
        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $manager);
        $this->postJson($decide($first), $form)->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->assertDatabaseCount('deposit_return_allocations', 0);
        $treasury->changePeriod($company, '2026-11', 'opened', (string) Str::uuid(), 'Mahsup', $manager);
        $this->post($decide($first), $form)->assertRedirect();
        $this->post($decide($first), $form)->assertRedirect();
        $this->assertDatabaseHas('deposit_returns', ['id' => $first, 'order_id' => $order, 'order_offset_cents' => 10000, 'account_id' => null]);
        $this->get($orderDetail)->assertOk()->assertSee('80,00 TL')->assertSee('Depozito mahsup kayıtları');
        $this->get(route('customers.deposits.index', [$company, $customer, 'tab' => 'returns']))->assertOk()->assertSee('Sipariş mahsubu');
        $this->assertSame('22000', (string) $treasury->balance($company, $cash));
        $this->assertDatabaseCount('stock_movements', 0);

        $this->actingAs($clerk)->post($receive, $makeReceipt())->assertRedirect();
        $second = DB::table('deposit_returns')->max('id');
        $this->actingAs($manager)->get($review($second))->assertOk()->assertDontSee('Siparişe mahsup et')->assertSee('120,00 TL');
        $this->postJson($decide($second), array_replace($form, ['expected_cents' => '12000']))
            ->assertUnprocessable()->assertJsonValidationErrors('order_id');
        $this->assertDatabaseCount('deposit_return_allocations', 1);
        $this->post($decide($second), ['decision' => 'approved', 'expected_cents' => '12000', 'account_id' => $cash])->assertRedirect();
        $this->assertSame('10000', (string) $treasury->balance($company, $cash));

        $dateOnly = array_replace($orderForm, ['operation' => (string) Str::uuid(), 'preferred_start' => null, 'preferred_end' => null]);
        $this->actingAs($clerk)->post($store, $dateOnly)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('orders', ['operation_id' => $dateOnly['operation'], 'preferred_date' => '2026-12-03',
            'preferred_start' => null, 'preferred_end' => null]);
        $this->assertDatabaseHas('deposit_returns', ['id' => $second, 'order_offset_cents' => 0, 'account_id' => $cash]);
    }

    public function test_delivery_type_is_validated_saved_and_preserved_on_retry(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $clerk = $this->staff($company, 'accounting', ['customers.orders.create']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Su', 'vat_rate' => 20]);
        DB::table('product_prices')->insert(['company_id' => $company, 'product_id' => $product, 'actor_id' => $clerk->id,
            'actor_name' => $clerk->name, 'price_type' => 'general', 'amount' => 100, 'effective_at' => now()->subDay()]);
        $store = route('customers.orders.store', [$company, $customer]);
        $form = ['operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail',
            'lines' => [['product_id' => $product, 'quantity' => 1]]];
        $this->actingAs($clerk)->get(route('customers.orders.index', [$company, $customer]))
            ->assertOk()->assertSee('Adrese teslim')->assertSee('Depodan alım')->assertSee('Araçtan satış');
        foreach (['', 'unknown'] as $invalid) {
            $this->postJson($store, $form + ['delivery_type' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('delivery_type');
        }
        $addressData = ['label' => 'Ev', 'district' => 'Adapazarı', 'province' => 'Sakarya', 'street' => 'İlk Sokak'];
        $address = DB::table('customer_addresses')->insertGetId(['customer_id' => $customer] + $addressData);
        $otherCustomer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Diğer', 'type' => 'individual']);
        $otherAddress = DB::table('customer_addresses')->insertGetId(['customer_id' => $otherCustomer] + $addressData);
        foreach ([null, $otherAddress] as $invalidAddress) {
            $this->postJson($store, $form + ['delivery_type' => 'address', 'address_id' => $invalidAddress])
                ->assertUnprocessable()->assertJsonValidationErrors('address_id');
        }
        foreach (['' => 'Belirtilmemiş', 'address' => 'Adrese teslim', 'warehouse_pickup' => 'Depodan alım', 'vehicle_sale' => 'Araçtan satış'] as $type => $label) {
            $form['operation'] = (string) Str::uuid();
            $payload = $type === '' ? $form : $form + ['delivery_type' => $type];
            if ($type === 'address') {
                $payload['address_id'] = $address;
            }
            $this->post($store, $payload)->assertSessionHasNoErrors()->assertRedirect();
            $order = DB::table('orders')->where('operation_id', $form['operation'])->value('id');
            $detail = route('customers.orders.show', [$company, $customer, $order]);
            if ($type === 'address') {
                DB::table('customer_addresses')->where('id', $address)->update(['street' => 'Yeni Sokak']);
                $this->post($store, $payload)->assertRedirect($detail);
                $this->get($detail)->assertOk()->assertSee('İlk Sokak')->assertDontSee('Yeni Sokak');
                $editAddress = route('customers.orders.address.update', [$company, $customer, $order]);
                $alternate = DB::table('customer_addresses')->insertGetId(['customer_id' => $customer, 'street' => 'Depo Sokağı'] + $addressData);
                $editForm = ['address_id' => $alternate, 'address_revision' => 0];
                $this->patchJson($editAddress, $editForm)->assertForbidden();
                $manager = $this->staff($company, 'admin', []);
                $this->actingAs($manager)->get($detail)->assertOk()->assertSee($editAddress);
                $this->patchJson($editAddress, array_replace($editForm, ['address_id' => $otherAddress]))
                    ->assertUnprocessable()->assertJsonValidationErrors('address_id');
                $this->patch($editAddress, $editForm)->assertRedirect($detail);
                DB::table('customer_addresses')->where('id', $alternate)->update(['street' => 'Sonraki Sokak']);
                $this->patch($editAddress, $editForm)->assertRedirect($detail);
                $this->assertDatabaseCount('order_address_changes', 1);
                $this->patchJson($editAddress, array_replace($editForm, ['address_id' => $address]))
                    ->assertUnprocessable()->assertJsonValidationErrors('address_edit');
                $this->actingAs($clerk)->get($detail)->assertOk()->assertSee('Teslimat adresi değişikliği')
                    ->assertSee('İlk Sokak')->assertSee('Depo Sokağı')->assertDontSee('Sonraki Sokak')->assertDontSee($editAddress);
            }
            $this->get($detail)->assertOk()->assertSee($label);
            $this->post($store, $payload)->assertRedirect($detail);
            $this->postJson($store, array_replace($payload, ['delivery_type' => $type === 'address' ? 'vehicle_sale' : 'address']))
                ->assertUnprocessable()->assertJsonValidationErrors('operation');
        }
        $this->assertDatabaseCount('orders', 4);
        $this->get($detail)->assertSee('Normal')->assertDontSee('Öncelikli olarak kaydedildi.');
        $form['operation'] = (string) Str::uuid();
        $this->postJson($store, $form + ['is_priority' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('is_priority');
        $priorityForm = $form + ['is_priority' => '1', 'delivery_type' => 'vehicle_sale'];
        $this->post($store, $priorityForm)->assertSessionHasNoErrors();
        $id = DB::table('orders')->where('operation_id', $form['operation'])->value('id');
        $priorityDetail = route('customers.orders.show', [$company, $customer, $id]);
        $this->get($priorityDetail)->assertOk()->assertSee('Öncelikli olarak kaydedildi.');
        $this->get(route('customers.orders.index', [$company, $customer]))->assertOk()->assertSee('Öncelikli olarak kaydedildi.');
        $this->post($store, $priorityForm)->assertRedirect($priorityDetail);
        $this->postJson($store, array_replace($priorityForm, ['is_priority' => '0']))
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->assertDatabaseCount('orders', 5);
    }

    private function staff(int $company, string $role, array $permissions): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => $role, 'name' => $role]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'profile_id' => $profile, 'user_id' => $user->id]);
        foreach (['customers.view', 'customers.orders.view', 'customers.deposits.view', ...$permissions] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
