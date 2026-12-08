<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CollectionAllocations;
use App\Support\CustomerAccount;
use App\Support\Deposits;
use App\Support\PosSettlements;
use App\Support\StockLedger;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_delivery_creates_stock_and_sale_atomically_and_applies_deposit_as_goods_are_delivered(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-30 10:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez']);
        $package = DB::table('deposit_packages')->insertGetId(['company_id' => $company, 'name' => 'Damacana']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'name' => 'Kasa', 'method' => 'cash']);
        $user = $this->staff($company, ['customers.orders.create', 'customers.orders.deliver', 'customers.account.view', 'customers.collections.create', 'stock.view', 'treasury.view', 'treasury.pos.settle'], 'accounting');
        $manager = $this->staff($company, [], 'admin');
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Su', 'vat_rate' => 20]);
        $other = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Şişe su', 'vat_rate' => 0]);
        $priceData = ['company_id' => $company, 'actor_id' => $user->id, 'actor_name' => $user->name, 'price_type' => 'general',
            'effective_at' => '2026-11-29 00:00:00.000000'];
        $price = DB::table('product_prices')->insertGetId($priceData + ['product_id' => $product, 'amount' => 100]);
        DB::table('product_price_bands')->insert(['product_price_id' => $price, 'starts_at' => 6, 'amount' => 80]);
        DB::table('product_prices')->insert($priceData + ['product_id' => $other, 'amount' => 50]);
        $stock = app(StockLedger::class);
        $stock->record($company, $warehouse, $product, (string) Str::uuid(), 5, '10');
        $stock->record($company, $warehouse, $product, (string) Str::uuid(), 10, '12');

        $this->actingAs($user)->post(route('customers.orders.store', [$company, $customer]), [
            'operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail',
            'lines' => [['product_id' => $product, 'quantity' => 10], ['product_id' => $other, 'quantity' => 1]],
        ])->assertRedirect();
        $order = DB::table('orders')->value('id');
        $line = DB::table('order_lines')->where('product_id', $product)->value('id');
        $otherLine = DB::table('order_lines')->where('product_id', $other)->value('id');
        $this->assertDatabaseHas('order_lines', ['id' => $line, 'shortage_at_acceptance' => 0]);
        $this->assertDatabaseHas('order_lines', ['id' => $otherLine, 'shortage_at_acceptance' => 1]);
        $page = route('customers.orders.show', [$company, $customer, $order]);
        $pending = route('customers.orders.pending', $company);
        $edit = route('customers.orders.recipient.update', [$company, $customer, $order]);
        $recipient = ['recipient_revision' => 0, 'recipient_name' => 'Deniz', 'recipient_phone' => '0555 123 45 67'];
        $this->patchJson($edit, $recipient)->assertForbidden();
        $scheduleUrl = route('customers.orders.schedule.update', [$company, $customer, $order]);
        $schedule = ['schedule_revision' => 0, 'preferred_date' => '03.12.2026', 'preferred_start' => '09:00', 'preferred_end' => '10:00'];
        $this->patchJson($scheduleUrl, $schedule)->assertForbidden();
        $this->actingAs($manager)->patchJson($scheduleUrl, array_replace($schedule, ['preferred_end' => '08:30']))
            ->assertUnprocessable()->assertJsonValidationErrors('preferred_end');
        $this->patch($scheduleUrl, $schedule)->assertRedirect($page);
        $this->patch($scheduleUrl, array_replace($schedule, ['preferred_date' => '03/12/2026']))->assertRedirect($page);
        $this->assertDatabaseCount('order_schedule_changes', 1);
        $clear = ['schedule_revision' => 0, 'preferred_date' => null, 'preferred_start' => null, 'preferred_end' => null];
        $this->patchJson($scheduleUrl, $clear)->assertUnprocessable()->assertJsonValidationErrors('schedule_edit');
        $clear['schedule_revision'] = DB::table('order_schedule_changes')->max('id');
        $this->patch($scheduleUrl, $clear)->assertRedirect($page);
        $this->actingAs($user)->get($page)->assertOk()->assertSee('Önceki: 03/12/2026')->assertSee('Yeni: Belirtilmemiş')->assertDontSee($scheduleUrl);
        $this->actingAs($manager)->get($page)->assertOk()->assertSee($edit);
        $this->patch($edit, $recipient)->assertRedirect($page);
        $this->patch($edit, $recipient)->assertRedirect($page);
        $this->assertDatabaseCount('order_recipient_changes', 1);
        $revised = array_replace($recipient, ['recipient_name' => 'Ece']);
        $this->patchJson($edit, $revised)->assertUnprocessable()->assertJsonValidationErrors('recipient_edit');
        $revised['recipient_revision'] = DB::table('order_recipient_changes')->max('id');
        $this->patch($edit, $revised)->assertRedirect($page);
        $this->actingAs($user)->get($page)->assertOk()->assertSee('Önceki: Deniz')->assertSee('Yeni: Ece')->assertDontSee($edit);
        $this->get($pending)->assertOk()->assertSee('<td>Su</td><td>10</td>', false)->assertSee('<td>Şişe su</td><td>1</td>', false);
        $this->get($pending.'?q=xyz')->assertOk()->assertSee('Aramanızla eşleşen bekleyen ürün yok.');
        $post = route('customers.orders.deliveries.store', [$company, $customer, $order]);
        $account = app(CustomerAccount::class);
        $deposits = app(Deposits::class);
        $deposits->issue($company, $customer, $package, (string) Str::uuid(), 1, 80000, '2026-11-28', $cash, $user);
        $return = $deposits->receive($company, $customer, $package, (string) Str::uuid(), $warehouse, 1, '2026-11-30', false, null, $user, $order);
        $deposits->decide($company, $customer, $return, 'approved', null, null, $manager, false, '80000', true);
        $this->assertSame('0', (string) $account->summary($company, $customer)['balance']);
        $this->assertSame(15, $stock->availableQuantity($company, $warehouse, $product));
        $this->assertDatabaseCount('order_deposit_applications', 0);
        $this->get($page)->assertOk()->assertSee('Teslimat kaydet')->assertSee('Şişe su · 1 adet eksik');
        $this->get(route('customers.orders.index', [$company, $customer]))->assertOk()->assertSee('Kabulde stok eksikti');

        $form = ['warehouse_id' => $warehouse, 'operation' => (string) Str::uuid(), 'quantities' => [$line => 6, $otherLine => 1]];
        $this->actingAs($manager)->postJson($post, $form)->assertForbidden();
        $this->actingAs($user)->postJson($post, $form)->assertUnprocessable()->assertJsonValidationErrors('quantities.'.$otherLine);
        $this->assertSame(15, $stock->availableQuantity($company, $warehouse, $product));
        $this->assertDatabaseCount('order_deliveries', 0);
        $this->assertDatabaseCount('stock_movements', 2);
        $form['quantities'] = [$line => 6];
        $treasury = app(Treasury::class);
        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $manager);
        $this->postJson($post, $form)->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $treasury->changePeriod($company, '2026-11', 'opened', (string) Str::uuid(), 'Teslimat', $manager);

        DB::table('product_prices')->insert(array_replace($priceData, ['product_id' => $product, 'amount' => 200, 'effective_at' => '2026-11-30 00:00:00.000001']));
        $editQuantity = route('customers.orders.quantity.update', [$company, $customer, $order, $line]);
        $increase = ['quantity' => 11, 'quantity_revision' => 0];
        $this->patchJson($editQuantity, $increase)->assertForbidden();
        $this->actingAs($manager)->patch($editQuantity, $increase)->assertRedirect($page);
        $this->patch($editQuantity, $increase)->assertRedirect($page);
        $this->assertDatabaseCount('order_quantity_changes', 1);
        $this->assertDatabaseHas('order_lines', ['id' => $line, 'quantity' => 11, 'net_cents' => 98000, 'gross_cents' => 117600]);
        $this->assertDatabaseHas('orders', ['id' => $order, 'total_cents' => 122600]);
        $this->patchJson($editQuantity, ['quantity' => 10, 'quantity_revision' => 0])->assertUnprocessable()->assertJsonValidationErrors('quantity_edit');
        $revision = DB::table('order_quantity_changes')->max('id');
        $this->patchJson($editQuantity, ['quantity' => 1, 'quantity_revision' => $revision])->assertUnprocessable()->assertJsonValidationErrors('quantity_edit');
        $this->patch($editQuantity, ['quantity' => 10, 'quantity_revision' => $revision])->assertRedirect($page);
        $this->actingAs($user)->get($page)->assertOk()->assertSee('Önceki: 11 adet')->assertDontSee($editQuantity);
        $this->post($post, $form)->assertRedirect($page);
        $this->post($post, $form)->assertRedirect($page);
        $this->assertSame(9, $stock->availableQuantity($company, $warehouse, $product));
        $recipient['recipient_revision'] = DB::table('order_recipient_changes')->max('id');
        $this->actingAs($manager)->patchJson($edit, $recipient)->assertUnprocessable()->assertJsonValidationErrors('recipient_edit');
        $this->assertDatabaseCount('order_recipient_changes', 2);
        $this->patchJson($editQuantity, $increase)->assertUnprocessable()->assertJsonValidationErrors('quantity_edit');
        $this->assertDatabaseCount('order_quantity_changes', 2);
        $schedule['schedule_revision'] = DB::table('order_schedule_changes')->max('id');
        $this->patchJson($scheduleUrl, $schedule)->assertUnprocessable()->assertJsonValidationErrors('schedule_edit');
        $this->assertDatabaseCount('order_schedule_changes', 2);
        $this->actingAs($user);
        $this->get($pending)->assertOk()->assertSee('<td>Su</td><td>4</td>', false);
        $byProduct = route('customers.orders.pending.product', [$company, $product]);
        $this->get($pending)->assertSee($byProduct);
        $this->get($byProduct)->assertOk()->assertSee($page)->assertSee('<td>4</td>', false);
        $this->assertDatabaseHas('order_deliveries', ['order_id' => $order, 'net_cents' => 58000, 'gross_cents' => 69600, 'cost' => '62']);
        $this->assertDatabaseHas('order_deposit_applications', ['order_id' => $order, 'amount_cents' => 69600]);
        $this->assertSame('0', (string) $account->summary($company, $customer)['balance']);
        $this->get($page)->assertOk()->assertSee('Kısmi teslim edildi')->assertSee('696,00 TL')->assertSee('Su · 6 adet');
        $remaining = array_replace($form, ['operation' => (string) Str::uuid(), 'quantities' => [$line => 5]]);
        $this->postJson($post, $remaining)->assertUnprocessable()->assertJsonValidationErrors('quantities.'.$line);

        $stock->record($company, $warehouse, $other, (string) Str::uuid(), 1, '4');
        $last = array_replace($form, ['operation' => (string) Str::uuid(), 'quantities' => [$line => 4, $otherLine => 1]]);
        $this->post($post, $last)->assertRedirect($page);
        $this->post($post, $last)->assertRedirect($page);
        $this->assertDatabaseCount('order_deliveries', 2);
        $this->get($pending)->assertOk()->assertSee('Teslimat bekleyen ürün yok.');
        $this->get($byProduct)->assertOk()->assertSee('Bu ürün için teslimat bekleyen sipariş yok.')->assertDontSee($page);
        $this->get($page)->assertOk()->assertSee('Sipariş kabul edildiğinde stok yetersizdi.')->assertSee('Şişe su · 1 adet eksik');
        $this->assertDatabaseHas('order_deliveries', ['order_id' => $order, 'net_cents' => 37000, 'gross_cents' => 43400, 'cost' => '52']);
        $this->assertDatabaseHas('orders', ['id' => $order, 'status' => 'delivered']);
        $this->assertSame('33000', (string) $account->summary($company, $customer)['balance']);
        $this->get($page)->assertOk()->assertSee('Teslim edildi')->assertDontSee('Teslimat kaydet');

        $deposits->issue($company, $customer, $package, (string) Str::uuid(), 1, 10000, '2026-11-29', $cash, $user);
        $return = $deposits->receive($company, $customer, $package, (string) Str::uuid(), $warehouse, 1, '2026-11-30', false, null, $user, $order);
        $deposits->decide($company, $customer, $return, 'approved', null, null, $manager, false, '10000', true);
        $this->assertDatabaseHas('order_deposit_applications', ['order_id' => $order, 'deposit_return_id' => $return, 'amount_cents' => 10000]);
        $this->assertSame('23000', (string) $account->summary($company, $customer)['balance']);
        $this->get(route('customers.account', [$company, $customer]))->assertOk()->assertSee('Teslimat satışı')->assertSee('Sipariş depozito mahsubu')->assertSee('230,00');
        $this->get(route('stock.show', [$company, $warehouse]))->assertOk()->assertSee('Sipariş teslimatı');
        $this->assertSame('90000', (string) $treasury->balance($company, $cash));

        $base = [$company, $customer, $order];
        $returnPage = route('customers.orders.returns.index', $base);
        $requestReturn = route('customers.orders.returns.store', $base);
        $deliveryLine = DB::table('order_delivery_lines')->where('order_line_id', $line)->orderBy('id')->value('id');
        $this->get($page)->assertOk()->assertSee('Ürün iadeleri');
        $this->get($returnPage)->assertOk()->assertDontSee('İade talebini kaydet');

        $requester = $this->staff($company, ['customers.orders.returns.request', 'customers.orders.returns.approve', 'customers.orders.returns.credit',
            'customers.orders.returns.pos.approve', 'treasury.view', 'treasury.pos.refunds.request'], 'admin');
        $approver = $this->staff($company, ['customers.orders.returns.approve', 'customers.orders.returns.credit', 'customers.orders.returns.payout',
            'customers.orders.returns.pos.approve', 'treasury.pos.refunds.confirm', 'customers.orders.returns.offset'], 'admin');
        $nonManager = $this->staff($company, ['customers.orders.returns.approve'], 'accounting');
        $returnForm = ['operation' => (string) Str::uuid(), 'delivery_line' => $deliveryLine, 'quantity' => 5, 'condition' => 'intact', 'reason' => 'Müşteri teslim aldıktan sonra getirdi'];
        $this->postJson($requestReturn, $returnForm)->assertForbidden();
        $this->actingAs($requester)->get($returnPage)->assertOk()->assertSee('6 adet')->assertSee('30.11.2026');
        $this->post($requestReturn, $returnForm)->assertRedirect($returnPage);
        $this->post($requestReturn, $returnForm)->assertRedirect($returnPage);
        $this->postJson($requestReturn, array_replace($returnForm, ['quantity' => 4]))->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->postJson($requestReturn, array_replace($returnForm, ['operation' => (string) Str::uuid(), 'quantity' => 2]))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('order_product_returns', 1);
        $this->assertSame(5, $stock->availableQuantity($company, $warehouse, $product));
        $firstReturn = DB::table('order_product_returns')->value('id');
        $decideFirst = route('customers.orders.returns.decide', [...$base, $firstReturn]);
        $this->post($decideFirst, ['decision' => 'approved'])->assertForbidden()->assertSee('başka bir yetkili yöneticiye bildirin');
        $this->actingAs($nonManager)->postJson($decideFirst, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($approver)->postJson($decideFirst, ['decision' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('decision_reason');
        $this->post($decideFirst, ['decision' => 'rejected', 'decision_reason' => 'Fiziksel sayım yeniden yapılacak'])->assertRedirect($returnPage);
        $this->postJson($decideFirst, ['decision' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('decision');

        $this->actingAs($requester)->post($requestReturn, array_replace($returnForm, [
            'operation' => (string) Str::uuid(), 'quantity' => 1, 'condition' => 'damaged',
        ]))->assertRedirect($returnPage);
        $damaged = DB::table('order_product_returns')->max('id');
        $this->actingAs($approver)->post(route('customers.orders.returns.decide', [...$base, $damaged]), ['decision' => 'approved'])->assertRedirect($returnPage);
        $this->assertSame(5, $stock->availableQuantity($company, $warehouse, $product));
        $this->assertDatabaseCount('order_product_return_movements', 0);

        $this->actingAs($requester)->post($requestReturn, array_replace($returnForm, ['operation' => (string) Str::uuid()]))->assertRedirect($returnPage);
        $intact = DB::table('order_product_returns')->max('id');
        $decideIntact = route('customers.orders.returns.decide', [...$base, $intact]);
        $this->actingAs($approver)->post($decideIntact, ['decision' => 'approved'])->assertRedirect($returnPage);
        $this->post($decideIntact, ['decision' => 'approved'])->assertRedirect($returnPage);
        $this->assertSame(10, $stock->availableQuantity($company, $warehouse, $product));
        $this->assertDatabaseCount('order_product_return_movements', 2);
        $restored = DB::table('order_product_return_movements as returned')
            ->join('stock_movements as movement', 'movement.id', '=', 'returned.stock_movement_id')
            ->join('stock_layers as layer', 'layer.receipt_id', '=', 'movement.id')
            ->where('returned.order_product_return_id', $intact)->orderBy('movement.id')->get(['movement.quantity', 'layer.unit_cost']);
        $this->assertSame([[4, 10.0], [1, 12.0]], $restored->map(fn (object $row): array => [(int) $row->quantity, (float) $row->unit_cost])->all());
        $this->assertSame('23000', (string) $account->summary($company, $customer)['balance']);
        $this->assertSame('90000', (string) $treasury->balance($company, $cash));
        $this->actingAs($user)->get($returnPage)->assertOk()->assertSee('İşlem geçmişi')->assertSee('Müşteri teslim aldıktan sonra getirdi')
            ->assertSee('Fiziksel sayım yeniden yapılacak')->assertSee('Onaylandı, stoğa alındı')->assertSee('satış stoğu dışında')
            ->assertDontSee('İade talebini kaydet')->assertDontSee('Karar gerekçesi (ret için zorunlu)');
        $this->get(route('stock.show', [$company, $warehouse]))->assertOk()->assertSee('Müşteri ürün iadesi')->assertSee('Orijinal stok girişi');
        $this->patch($decideIntact)->assertMethodNotAllowed();

        $creditForm = ['expected_cents' => 19200, 'credit_reason' => 'Teslimat borcu için kısmi iade'];
        $this->actingAs($approver)->postJson(route('customers.orders.returns.credit', [...$base, $intact]), [
            'expected_cents' => 58000, 'credit_reason' => 'Depozito ile kapatılmış satış',
        ])->assertUnprocessable()->assertJsonValidationErrors('credit');
        $this->postJson(route('customers.orders.returns.credit', [...$base, $intact]), [
            'mode' => 'payout', 'expected_cents' => 58000, 'expected_payout' => 58000,
            'payout_account' => $cash, 'payout_reference' => 'DEPOZİTO', 'credit_reason' => 'Depozito ile kapatılmış satış',
        ])->assertUnprocessable()->assertJsonValidationErrors('credit');
        $lastLine = DB::table('order_delivery_lines')->where('order_line_id', $line)->max('id');
        $this->actingAs($requester)->post($requestReturn, array_replace($returnForm, [
            'operation' => (string) Str::uuid(), 'delivery_line' => $lastLine, 'quantity' => 2,
        ]))->assertRedirect($returnPage);
        $lastReturn = DB::table('order_product_returns')->max('id');
        $creditRoute = route('customers.orders.returns.credit', [...$base, $lastReturn]);
        $this->actingAs($approver)->postJson($creditRoute, $creditForm)->assertUnprocessable()->assertJsonValidationErrors('credit');
        $this->post(route('customers.orders.returns.decide', [...$base, $lastReturn]), ['decision' => 'approved'])->assertRedirect($returnPage);
        $this->actingAs($requester)->post($creditRoute, $creditForm)->assertForbidden()->assertSee('başka bir yetkili yöneticiye bildirin');
        $this->actingAs($user)->postJson($creditRoute, $creditForm)->assertForbidden();
        $this->actingAs($approver)->get($returnPage)->assertOk()->assertSee('Borçtan 192,00 TL düş');
        $this->postJson($creditRoute, array_replace($creditForm, ['expected_cents' => 19199]))->assertUnprocessable()->assertJsonValidationErrors('credit');
        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $manager);
        $this->postJson($creditRoute, $creditForm)->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $treasury->changePeriod($company, '2026-11', 'opened', (string) Str::uuid(), 'İade mahsubu', $manager);
        $this->post($creditRoute, $creditForm)->assertRedirect($returnPage);
        $this->post($creditRoute, $creditForm)->assertRedirect($returnPage);
        $this->postJson($creditRoute, array_replace($creditForm, ['credit_reason' => 'Değiştir']))->assertUnprocessable()->assertJsonValidationErrors('credit');
        $this->assertDatabaseCount('order_product_return_credits', 1);
        $this->assertSame('3800', (string) $account->summary($company, $customer)['balance']);
        $this->assertSame('90000', (string) $treasury->balance($company, $cash));
        $this->assertSame(12, $stock->availableQuantity($company, $warehouse, $product));
        $this->actingAs($user)->get($returnPage)->assertOk()->assertSee('Teslimat borcu için kısmi iade')->assertDontSee('Cari mahsup gerekçesi');
        $this->get($page)->assertOk()->assertSee('Cari borçtan düşülen ürün iadesi')->assertSee('38,00 TL');
        $accountPage = route('customers.account', [$company, $customer]);
        $this->get($accountPage)->assertOk()->assertSee('Ürün iadesi bedeli');
        $this->post(route('customers.collections.store', [$company, $customer]), [
            'collection_operation' => (string) Str::uuid(), 'amount' => '38,00', 'collection_date' => '30/11/2026',
            'account_id' => $cash, 'order_id' => $order, 'reference' => 'Son bakiye',
        ])->assertRedirect($accountPage);
        $this->assertDatabaseHas('customer_collection_allocations', ['order_delivery_id' => DB::table('order_deliveries')->max('id'), 'amount_cents' => 3800]);
        $this->assertSame('0', (string) $account->summary($company, $customer)['balance']);

        $bank = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'name' => 'İade bankası', 'method' => 'bank']);
        $treasury->recordMovement($company, [
            'account_id' => $bank, 'destination_id' => null, 'operation' => (string) Str::uuid(), 'kind' => 'opening',
            'amount_cents' => 10000, 'movement_date' => '2026-11-30', 'note' => 'Banka açılışı',
        ], $manager);
        $this->post(route('customers.orders.store', [$company, $customer]), [
            'operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail',
            'lines' => [['product_id' => $product, 'quantity' => 2]],
        ])->assertRedirect();
        $paidOrder = DB::table('orders')->max('id');
        $paidOrderLine = DB::table('order_lines')->where('order_id', $paidOrder)->value('id');
        $paidBase = [$company, $customer, $paidOrder];
        $paidPage = route('customers.orders.returns.index', $paidBase);
        $this->post(route('customers.orders.deliveries.store', $paidBase), [
            'operation' => (string) Str::uuid(), 'warehouse_id' => $warehouse, 'quantities' => [$paidOrderLine => 2],
        ])->assertRedirect();
        $this->post(route('customers.collections.store', [$company, $customer]), [
            'collection_operation' => (string) Str::uuid(), 'amount' => '300,00', 'collection_date' => '30/11/2026',
            'account_id' => $cash, 'order_id' => $paidOrder, 'reference' => 'Kısmi ödeme',
        ])->assertRedirect($accountPage);
        $paidDeliveryLine = DB::table('order_delivery_lines')->where('order_line_id', $paidOrderLine)->value('id');
        $this->assertSame('18000', (string) $account->summary($company, $customer)['balance']);

        foreach ([[$bank, 6000, 'BANKA-60'], [$cash, 24000, 'FİŞ-240']] as [$fund, $payout, $reference]) {
            $this->actingAs($requester)->post(route('customers.orders.returns.store', $paidBase), array_replace($returnForm, [
                'operation' => (string) Str::uuid(), 'delivery_line' => $paidDeliveryLine, 'quantity' => 1,
            ]))->assertRedirect($paidPage);
            $paidReturn = DB::table('order_product_returns')->max('id');
            $this->actingAs($approver)->post(route('customers.orders.returns.decide', [...$paidBase, $paidReturn]), [
                'decision' => 'approved',
            ])->assertRedirect($paidPage);
            $payoutRoute = route('customers.orders.returns.credit', [...$paidBase, $paidReturn]);
            $payoutForm = ['mode' => 'payout', 'expected_cents' => 24000, 'expected_payout' => $payout,
                'payout_account' => $fund, 'payout_reference' => $reference, 'credit_reason' => 'Müşteriye ödeme yapıldı'];
            $this->actingAs($requester)->postJson($payoutRoute, $payoutForm)->assertForbidden();
            $this->actingAs($approver)->postJson($payoutRoute, array_replace($payoutForm, ['expected_payout' => $payout - 1]))
                ->assertUnprocessable()->assertJsonValidationErrors('credit');
            $this->postJson($payoutRoute, array_replace($payoutForm, ['payout_account' => $bank + 100]))
                ->assertUnprocessable()->assertJsonValidationErrors('payout_account');
            $this->get($paidPage)->assertOk()->assertSee($payout === 6000 ? '60,00 TL ödemeyi kaydet' : '240,00 TL ödemeyi kaydet');
            $this->post($payoutRoute, $payoutForm)->assertRedirect($paidPage);
            $this->post($payoutRoute, $payoutForm)->assertRedirect($paidPage);
            $this->assertDatabaseHas('order_product_return_credits', ['order_product_return_id' => $paidReturn, 'amount_cents' => 24000,
                'payout_cents' => $payout, 'payout_account_id' => $fund, 'payout_reference' => $reference]);
            $this->assertSame('0', (string) $account->summary($company, $customer)['balance']);
        }
        $this->assertDatabaseCount('order_product_return_credits', 3);
        $this->assertSame('4000', (string) $treasury->balance($company, $bank));
        $this->assertSame('99800', (string) $treasury->balance($company, $cash));
        $this->actingAs($user)->get($paidPage)->assertOk()->assertSee('BANKA-60')->assertSee('FİŞ-240');
        $this->get($accountPage)->assertOk()->assertSee('Müşteriye ürün iadesi ödemesi');
        $this->get(route('treasury.statement', [$company, $bank]))->assertOk()->assertSee('Ürün iadesi ödemesi')->assertSee('BANKA-60');

        $this->post(route('customers.orders.store', [$company, $customer]), [
            'operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail',
            'lines' => [['product_id' => $product, 'quantity' => 2]],
        ])->assertRedirect();
        $posOrder = DB::table('orders')->max('id');
        $posLine = DB::table('order_lines')->where('order_id', $posOrder)->value('id');
        $posBase = [$company, $customer, $posOrder];
        $this->post(route('customers.orders.deliveries.store', $posBase), [
            'operation' => (string) Str::uuid(), 'warehouse_id' => $warehouse, 'quantities' => [$posLine => 2],
        ])->assertRedirect();
        $account->collectPos($company, $customer, ['operation_id' => (string) Str::uuid(), 'amount_cents' => 48000,
            'collection_date' => '2026-11-30', 'reference' => 'POS-URUN'], $user, 'T1', $posOrder);
        $receipt = DB::table('customer_pos_receipts')->value('id');
        $posDeliveryLine = DB::table('order_delivery_lines')->where('order_line_id', $posLine)->value('id');
        $this->actingAs($requester)->post(route('customers.orders.returns.store', $posBase), array_replace($returnForm, [
            'operation' => (string) Str::uuid(), 'delivery_line' => $posDeliveryLine, 'quantity' => 1,
        ]))->assertRedirect();
        $posReturn = DB::table('order_product_returns')->max('id');
        $posArgs = [...$posBase, $posReturn];
        $posPage = route('customers.orders.returns.pos.index', $posArgs);
        $posApprove = route('customers.orders.returns.pos.approve', $posArgs);
        $posForm = ['pos_receipt' => $receipt, 'expected_cents' => 24000, 'operation' => (string) Str::uuid(), 'reason' => 'Ürün için kart iadesi'];
        $this->actingAs($approver)->postJson($posApprove, $posForm)->assertUnprocessable()->assertJsonValidationErrors('pos_receipt');
        $this->post(route('customers.orders.returns.decide', $posArgs), ['decision' => 'approved'])->assertRedirect();
        app(PosSettlements::class)->settle($company, $receipt, [
            'bank_account_id' => $bank, 'settled_on' => '2026-11-30', 'commission_cents' => 1000, 'reference' => null,
        ], $user);
        $this->actingAs($requester)->post($posApprove, $posForm)->assertForbidden()->assertSee('Talebi başka bir yöneticiye bildirin');
        $fullForm = ['operation' => (string) Str::uuid(), 'reason' => 'POS tahsilatının tamamı'];
        $fullRefund = route('treasury.pos.refunds.store', [$company, $receipt]);
        $this->actingAs($approver)->get($posPage)->assertOk()->assertSee('240,00 TL POS iadesini onayla');
        $this->post($posApprove, $posForm)->assertRedirect($posPage);
        $this->post($posApprove, $posForm)->assertRedirect($posPage);
        $firstApproval = DB::table('order_product_pos_refunds')->value('id');
        $this->assertSame('51000', (string) $treasury->balance($company, $bank));
        $this->assertDatabaseCount('order_product_return_credits', 3);
        $this->actingAs($requester)->postJson($fullRefund, $fullForm)->assertUnprocessable()->assertJsonValidationErrors('receipt');
        $this->actingAs($approver)->post(route('customers.orders.returns.pos.cancel', [...$posArgs, $firstApproval]), [
            'cancellation_reason' => 'Sağlayıcıya gönderilmedi',
        ])->assertRedirect($posPage);
        $this->post($posApprove, array_replace($posForm, ['operation' => (string) Str::uuid()]))->assertRedirect($posPage);
        $activeApproval = DB::table('order_product_pos_refunds')->max('id');
        $confirm = route('customers.orders.returns.pos.confirm', [...$posArgs, $activeApproval]);
        $confirmation = ['confirmed_on' => '30.11.2026', 'provider_reference' => 'URUN-POS-01'];
        $this->postJson($confirm, array_replace($confirmation, ['confirmed_on' => '29/11/2026']))->assertUnprocessable()->assertJsonValidationErrors('confirmed_on');
        $this->actingAs($requester)->postJson($confirm, $confirmation)->assertForbidden();
        $this->actingAs($approver)->post($confirm, $confirmation)->assertRedirect($posPage);
        $this->post($confirm, $confirmation)->assertRedirect($posPage);
        $this->assertSame('27000', (string) $treasury->balance($company, $bank));
        $this->assertSame('0', (string) $account->summary($company, $customer)['balance']);
        $this->assertDatabaseCount('order_product_return_credits', 4);
        $this->actingAs($requester)->postJson($fullRefund, $fullForm)->assertUnprocessable()->assertJsonValidationErrors('receipt');
        $this->actingAs($user)->get($posPage)->assertOk()->assertSee('Sağlayıcı teyit etti')->assertSee('URUN-POS-01')
            ->assertSee('Sağlayıcıya gönderilmedi')->assertDontSee('Teyidi kaydet');

        $pendingPage = route('treasury.pos.index', [$company, 'bekleyen' => 1]);
        foreach ([2, 1] as $quantity) {
            $this->travelTo(Carbon::parse('2026-11-30 10:00', 'Europe/Istanbul'));
            $this->actingAs($user)->post(route('customers.orders.store', [$company, $customer]), [
                'operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail',
                'lines' => [['product_id' => $product, 'quantity' => $quantity]],
            ])->assertRedirect();
            $pendingOrder = DB::table('orders')->max('id');
            $pendingLine = DB::table('order_lines')->where('order_id', $pendingOrder)->value('id');
            $pendingBase = [$company, $customer, $pendingOrder];
            $this->post(route('customers.orders.deliveries.store', $pendingBase), [
                'operation' => (string) Str::uuid(), 'warehouse_id' => $warehouse, 'quantities' => [$pendingLine => $quantity],
            ])->assertRedirect();
            $account->collectPos($company, $customer, ['operation_id' => (string) Str::uuid(), 'amount_cents' => 24000 * $quantity,
                'collection_date' => '2026-11-30', 'reference' => 'POS-BEKLEYEN-'.$quantity], $user, 'T1', $pendingOrder);
            $pendingReceipt = DB::table('customer_pos_receipts')->max('id');
            $pendingDeliveryLine = DB::table('order_delivery_lines')->where('order_line_id', $pendingLine)->value('id');
            $this->actingAs($requester)->post(route('customers.orders.returns.store', $pendingBase), array_replace($returnForm, [
                'operation' => (string) Str::uuid(), 'delivery_line' => $pendingDeliveryLine, 'quantity' => 1,
            ]))->assertRedirect();
            $pendingReturn = DB::table('order_product_returns')->max('id');
            $pendingArgs = [...$pendingBase, $pendingReturn];
            $this->actingAs($approver)->post(route('customers.orders.returns.decide', $pendingArgs), ['decision' => 'approved'])->assertRedirect();
            $this->get(route('customers.orders.returns.pos.index', $pendingArgs))->assertOk()->assertSee('POS-BEKLEYEN-'.$quantity);
            $this->post(route('customers.orders.returns.pos.approve', $pendingArgs), array_replace($posForm, [
                'pos_receipt' => $pendingReceipt, 'operation' => (string) Str::uuid(),
            ]))->assertRedirect();
            $pendingApproval = DB::table('order_product_pos_refunds')->max('id');
            $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Europe/Istanbul'));
            $bankBefore = (string) $treasury->balance($company, $bank);
            $this->post(route('customers.orders.returns.pos.confirm', [...$pendingArgs, $pendingApproval]), [
                'confirmed_on' => '01/12/2026', 'provider_reference' => 'KART-ONCE-'.$quantity,
            ])->assertRedirect();
            $this->assertDatabaseHas('order_product_return_credits', ['order_product_return_id' => $pendingReturn,
                'payout_cents' => 24000, 'payout_account_id' => null]);
            $this->assertSame('0', (string) $account->summary($company, $customer)['balance']);
            $this->assertSame($bankBefore, (string) $treasury->balance($company, $bank));

            $settle = route('treasury.pos.settle', [$company, $pendingReceipt]);
            $settleForm = ['bank_account_id' => $bank, 'settled_on' => '01.12.2026', 'commission' => '5,00'];
            $this->actingAs($user);
            if ($quantity === 2) {
                $this->get($pendingPage)->assertOk()->assertViewHas('pendingCents', '24000')->assertSee('Geçiş öncesi iade 240,00 TL');
                $this->postJson($settle, array_replace($settleForm, ['settled_on' => '30.11.2026']))->assertUnprocessable()->assertJsonValidationErrors('settled_on');
                $this->postJson($settle, array_replace($settleForm, ['commission' => '240,00']))->assertUnprocessable()->assertJsonValidationErrors('commission');
                $this->post($settle, $settleForm)->assertRedirect();
                $this->post($settle, $settleForm)->assertRedirect();
                $this->assertDatabaseHas('pos_settlements', ['customer_pos_receipt_id' => $pendingReceipt, 'net_cents' => 23500]);
                $this->assertSame('50500', (string) $treasury->balance($company, $bank));
            } else {
                $this->postJson($settle, $settleForm)->assertUnprocessable()->assertJsonValidationErrors('receipt');
                $this->assertDatabaseMissing('pos_settlements', ['customer_pos_receipt_id' => $pendingReceipt]);
            }
            $this->get($pendingPage)->assertOk()->assertViewHas('pendingCents', '0')->assertSee('POS kaydı yok.');
            $this->assertDatabaseHas('customer_pos_receipts', ['id' => $pendingReceipt]);
            $this->assertSame(24000 * $quantity, (int) DB::table('customer_collections')->where('id', DB::table('customer_pos_receipts')->where('id', $pendingReceipt)->value('customer_collection_id'))->value('amount_cents'));
        }

        $this->actingAs($user)->post(route('customers.orders.store', [$company, $customer]), [
            'operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail',
            'lines' => [['product_id' => $product, 'quantity' => 2]],
        ])->assertRedirect();
        $mixedOrder = DB::table('orders')->max('id');
        $mixedLine = DB::table('order_lines')->where('order_id', $mixedOrder)->value('id');
        $mixedBase = [$company, $customer, $mixedOrder];
        $this->post(route('customers.orders.deliveries.store', $mixedBase), [
            'operation' => (string) Str::uuid(), 'warehouse_id' => $warehouse, 'quantities' => [$mixedLine => 2],
        ])->assertRedirect();
        $account->collectPos($company, $customer, ['operation_id' => (string) Str::uuid(), 'amount_cents' => 30000,
            'collection_date' => '2026-12-01', 'reference' => 'POS-KARMA'], $user, 'T1', $mixedOrder);
        $mixedReceipt = DB::table('customer_pos_receipts')->max('id');
        $mixedDelivery = DB::table('order_deliveries')->where('order_id', $mixedOrder)->value('id');
        $mixedDeliveryLine = DB::table('order_delivery_lines')->where('order_line_id', $mixedLine)->value('id');
        $this->actingAs($requester)->post(route('customers.orders.returns.store', $mixedBase), array_replace($returnForm, [
            'operation' => (string) Str::uuid(), 'delivery_line' => $mixedDeliveryLine, 'quantity' => 1,
        ]))->assertRedirect();
        $mixedReturn = DB::table('order_product_returns')->max('id');
        $mixedArgs = [...$mixedBase, $mixedReturn];
        $mixedPage = route('customers.orders.returns.pos.index', $mixedArgs);
        $mixedApprovalRoute = route('customers.orders.returns.pos.approve', $mixedArgs);
        $mixedForm = array_replace($posForm, ['pos_receipt' => $mixedReceipt, 'expected_payout' => 6000, 'operation' => (string) Str::uuid()]);
        $this->actingAs($approver)->post(route('customers.orders.returns.decide', $mixedArgs), ['decision' => 'approved'])->assertRedirect();
        $this->get($mixedPage)->assertOk()->assertSee('Borçtan düşülecek 180,00 TL')->assertSee('Karta iade edilecek 60,00 TL');
        $this->postJson($mixedApprovalRoute, array_replace($mixedForm, ['expected_payout' => 5999]))->assertUnprocessable()->assertJsonValidationErrors('pos_receipt');
        $this->post($mixedApprovalRoute, $mixedForm)->assertRedirect($mixedPage);
        $this->post($mixedApprovalRoute, $mixedForm)->assertRedirect($mixedPage);
        $mixedApproval = DB::table('order_product_pos_refunds')->max('id');
        $this->assertDatabaseHas('order_product_pos_refunds', ['id' => $mixedApproval, 'debt_cents' => 18000, 'amount_cents' => 6000, 'credit_id' => null]);
        $this->assertSame('18000', (string) $account->summary($company, $customer)['balance']);
        $this->assertDatabaseMissing('order_product_return_credits', ['order_product_return_id' => $mixedReturn]);
        $this->actingAs($user)->get(route('customers.orders.show', $mixedBase))->assertOk()
            ->assertSee('POS teyidi bekleyen mahsup')->assertDontSee('Bu sipariş için tahsilat kaydet');
        $this->postJson(route('customers.collections.store', [$company, $customer]), [
            'collection_operation' => (string) Str::uuid(), 'amount' => '10', 'collection_date' => '01.12.2026',
            'account_id' => $cash, 'order_id' => $mixedOrder, 'reference' => 'Ayrılmış borç ikinci kez tahsil edilmemeli',
        ])->assertUnprocessable()->assertJsonValidationErrors('order_id');
        $this->assertDatabaseMissing('customer_collections', ['reference' => 'Ayrılmış borç ikinci kez tahsil edilmemeli']);
        $this->actingAs($approver)->post(route('customers.orders.returns.pos.cancel', [...$mixedArgs, $mixedApproval]), [
            'cancellation_reason' => 'Henüz sağlayıcıya bildirilmedi',
        ])->assertRedirect($mixedPage);
        $this->assertSame(18000, app(CollectionAllocations::class)->unpaidDelivery($company, $customer, $mixedOrder, $mixedDelivery, '2026-12-01'));
        $this->post($mixedApprovalRoute, array_replace($mixedForm, ['operation' => (string) Str::uuid()]))->assertRedirect($mixedPage);
        $activeMixedApproval = DB::table('order_product_pos_refunds')->max('id');
        $mixedConfirm = route('customers.orders.returns.pos.confirm', [...$mixedArgs, $activeMixedApproval]);
        $mixedConfirmation = ['confirmed_on' => '01.12.2026', 'provider_reference' => 'KARMA-60'];
        $this->post($mixedConfirm, $mixedConfirmation)->assertRedirect($mixedPage);
        $this->post($mixedConfirm, $mixedConfirmation)->assertRedirect($mixedPage);
        $this->assertDatabaseHas('order_product_return_credits', ['order_product_return_id' => $mixedReturn, 'amount_cents' => 24000,
            'payout_cents' => 6000, 'payout_account_id' => null]);
        $this->assertSame('0', (string) $account->summary($company, $customer)['balance']);
        $this->actingAs($user)->get($pendingPage)->assertOk()->assertViewHas('pendingCents', '24000');

        $orderForm = ['channel' => 'phone', 'price_channel' => 'retail', 'lines' => [['product_id' => $product, 'quantity' => 2]]];
        $this->post(route('customers.orders.store', [$company, $customer]), $orderForm + ['operation' => (string) Str::uuid()])->assertRedirect();
        $sourceOrder = DB::table('orders')->max('id');
        $sourceBase = [$company, $customer, $sourceOrder];
        $sourceLine = DB::table('order_lines')->where('order_id', $sourceOrder)->value('id');
        $this->post(route('customers.orders.deliveries.store', $sourceBase), [
            'operation' => (string) Str::uuid(), 'warehouse_id' => $warehouse, 'quantities' => [$sourceLine => 2],
        ])->assertRedirect();
        $this->post(route('customers.collections.store', [$company, $customer]), [
            'collection_operation' => (string) Str::uuid(), 'amount' => '400', 'collection_date' => '01.12.2026',
            'account_id' => $cash, 'order_id' => $sourceOrder, 'reference' => 'Mahsup kaynağı',
        ])->assertRedirect($accountPage);
        $cashBeforeOffset = (string) $treasury->balance($company, $cash);
        $this->post(route('customers.orders.store', [$company, $customer]), $orderForm + ['operation' => (string) Str::uuid()])->assertRedirect();
        $targetOrder = DB::table('orders')->max('id');
        $targetBase = [$company, $customer, $targetOrder];
        $targetLine = DB::table('order_lines')->where('order_id', $targetOrder)->value('id');
        $otherCustomer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Başka müşteri', 'type' => 'individual']);
        $this->post(route('customers.orders.store', [$company, $otherCustomer]), $orderForm + ['operation' => (string) Str::uuid()])->assertRedirect();
        $foreignOrder = DB::table('orders')->max('id');

        $sourceDeliveryLine = DB::table('order_delivery_lines')->where('order_line_id', $sourceLine)->value('id');
        $this->actingAs($requester)->post(route('customers.orders.returns.store', $sourceBase), array_replace($returnForm, [
            'operation' => (string) Str::uuid(), 'delivery_line' => $sourceDeliveryLine, 'quantity' => 2,
        ]))->assertRedirect();
        $offsetReturn = DB::table('order_product_returns')->max('id');
        $offsetArgs = [...$sourceBase, $offsetReturn];
        $offsetPage = route('customers.orders.returns.offset.options', $offsetArgs);
        $offsetRoute = route('customers.orders.returns.offset.store', $offsetArgs);
        $offsetForm = ['expected_cents' => 48000, 'expected_offset' => 40000, 'offset_order' => $targetOrder, 'credit_reason' => 'Yeni siparişe aktarıldı'];
        $this->get($offsetPage)->assertForbidden();
        $this->actingAs($approver)->post(route('customers.orders.returns.decide', $offsetArgs), ['decision' => 'approved'])->assertRedirect();
        $this->get($offsetPage)->assertOk()->assertSee('Yeni siparişe aktarılacak')->assertSee('400,00 TL')
            ->assertSee('Sipariş '.$targetOrder)->assertDontSee('Sipariş '.$foreignOrder);
        $this->postJson($offsetRoute, array_replace($offsetForm, ['offset_order' => $foreignOrder]))->assertUnprocessable()->assertJsonValidationErrors('offset_order');
        $this->postJson($offsetRoute, array_replace($offsetForm, ['offset_order' => $sourceOrder]))->assertUnprocessable()->assertJsonValidationErrors('offset_order');
        $this->postJson($offsetRoute, array_replace($offsetForm, ['expected_offset' => 40001]))->assertUnprocessable()->assertJsonValidationErrors('credit');
        $this->post($offsetRoute, $offsetForm)->assertRedirect();
        $this->post($offsetRoute, $offsetForm)->assertRedirect();
        $this->assertDatabaseHas('order_product_return_credits', ['order_product_return_id' => $offsetReturn, 'amount_cents' => 48000,
            'offset_cents' => 40000, 'offset_order_id' => $targetOrder, 'payout_cents' => 0]);
        $this->assertDatabaseCount('order_product_return_offset_applications', 0);
        $this->assertSame('-40000', (string) $account->summary($company, $customer)['balance']);

        $targetPage = route('customers.orders.show', $targetBase);
        $this->actingAs($user)->get($targetPage)->assertOk()->assertSee('Teslimat bekleyen ürün iadesi mahsubu')->assertSee('Kaynak sipariş '.$sourceOrder);
        foreach ([24000, 16000] as $applied) {
            $shipment = ['operation' => (string) Str::uuid(), 'warehouse_id' => $warehouse, 'quantities' => [$targetLine => 1]];
            $this->post(route('customers.orders.deliveries.store', $targetBase), $shipment)->assertRedirect();
            $this->post(route('customers.orders.deliveries.store', $targetBase), $shipment)->assertRedirect();
            $this->assertDatabaseHas('order_product_return_offset_applications', [
                'order_delivery_id' => DB::table('order_deliveries')->where('order_id', $targetOrder)->max('id'), 'amount_cents' => $applied,
            ]);
        }
        $this->assertDatabaseCount('order_product_return_offset_applications', 2);
        $this->assertSame('8000', (string) $account->summary($company, $customer)['balance']);
        $this->assertSame($cashBeforeOffset, (string) $treasury->balance($company, $cash));
        $this->get($targetPage)->assertOk()->assertSee('Uygulanan ürün iadesi mahsubu')->assertSee('80,00 TL');
        $this->get(route('customers.orders.returns.index', $sourceBase))->assertOk()->assertSee('400,00 TL yeni sipariş mahsubu');
        $this->post(route('customers.collections.store', [$company, $customer]), [
            'collection_operation' => (string) Str::uuid(), 'amount' => '80', 'collection_date' => '01.12.2026',
            'account_id' => $cash, 'order_id' => $targetOrder, 'reference' => 'Mahsup sonrası kalan bakiye',
        ])->assertRedirect($accountPage);
        $lastDelivery = DB::table('order_deliveries')->where('order_id', $targetOrder)->max('id');
        $this->assertDatabaseHas('customer_collection_allocations', ['order_delivery_id' => $lastDelivery, 'amount_cents' => 8000]);
        $this->assertSame('0', (string) $account->summary($company, $customer)['balance']);
    }

    public function test_pending_demand_combines_orders_from_different_customers(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $user = $this->staff($company, ['customers.orders.create'], 'accounting');
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Damacana', 'vat_rate' => 20]);
        DB::table('product_prices')->insert(['company_id' => $company, 'product_id' => $product, 'actor_id' => $user->id,
            'actor_name' => $user->name, 'price_type' => 'general', 'amount' => 100, 'effective_at' => now()->subDay()]);
        $this->actingAs($user);
        foreach ([2, 5] as $quantity) {
            $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri '.$quantity, 'type' => 'individual']);
            $this->post(route('customers.orders.store', [$company, $customer]), [
                'operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail',
                'lines' => [['product_id' => $product, 'quantity' => $quantity]],
            ])->assertSessionHasNoErrors();
        }
        $this->get(route('customers.orders.pending', [$company, 'q' => 'Dam']))
            ->assertOk()->assertSee('<td>Damacana</td><td>7</td>', false);
        $order = DB::table('orders')->where('customer_id', $customer)->first();
        $extra = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Cam şişe', 'vat_rate' => 20]);
        $base = ['company_id' => $company, 'product_id' => $extra, 'actor_id' => $user->id, 'actor_name' => $user->name, 'price_type' => 'general'];
        $originalPrice = DB::table('product_prices')->insertGetId($base + ['amount' => 10, 'effective_at' => now()->subDay()]);
        DB::table('product_price_bands')->insert(['product_price_id' => $originalPrice, 'starts_at' => 3, 'amount' => 8]);
        DB::table('product_prices')->insert($base + ['amount' => 35, 'effective_at' => now()->addSecond()]);
        DB::table('product_prices')->insert($base + ['group_name' => 'Yeni grup', 'amount' => 3, 'effective_at' => now()->subDay()]);
        DB::table('customers')->where('id', $customer)->update(['group_name' => 'Yeni grup']);
        $add = route('customers.orders.lines.store', [$company, $customer, $order->id]);
        $payload = ['operation' => (string) Str::uuid(), 'added_quantity' => 3, 'product_id' => $extra];
        $this->postJson($add, $payload)->assertForbidden();
        $manager = $this->staff($company, ['products.update'], 'admin');
        $this->travel(2)->minutes();
        $this->actingAs($manager)->patch(route('products.update', [$company, $extra]), [
            'supplier_id' => $supplier, 'name' => 'Cam şişe', 'units_per_pack' => 1, 'vat_rate' => 10,
            'active' => 1, 'store_visible' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('product_vat_changes', ['product_id' => $extra, 'previous_rate' => 20]);
        $this->post($add, $payload)->assertRedirect(route('customers.orders.show', [$company, $customer, $order->id]));
        $this->post($add, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('order_lines', ['order_id' => $order->id, 'product_id' => $extra, 'quantity' => 3,
            'net_cents' => 2800, 'gross_cents' => 3360, 'product_price_id' => $originalPrice]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'total_cents' => $order->total_cents + 3360]);
        $this->assertDatabaseCount('order_line_additions', 1);
        $this->postJson($add, array_replace($payload, ['operation' => (string) Str::uuid()]))->assertUnprocessable()->assertJsonValidationErrors('line_edit');
        $this->actingAs($user)->get(route('customers.orders.show', [$company, $customer, $order->id]))->assertOk()->assertSee('Ürün eklendi · Cam şişe');
        $other = DB::table('companies')->insertGetId(['name' => 'Diğer firma']);
        $this->get(route('customers.orders.pending.product', [$company, $product]))->assertOk()
            ->assertSee('Müşteri 2')->assertSee('Müşteri 5')->assertSee('<td>5</td>', false);
        $this->get(route('customers.orders.pending', $other))->assertNotFound();
        $this->actingAs($this->staff($other, [], 'accounting'))->get(route('customers.orders.pending', $other))
            ->assertOk()->assertSee('Teslimat bekleyen ürün yok.');
        $this->get(route('customers.orders.pending.product', [$other, $product]))->assertNotFound();
    }

    private function staff(int $company, array $permissions, string $role): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => $role, 'name' => $role.' '.$user->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'profile_id' => $profile, 'user_id' => $user->id]);
        foreach (['customers.view', 'customers.orders.view', ...$permissions] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
