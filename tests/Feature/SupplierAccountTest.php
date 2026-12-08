<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\ImportWorkbook;
use Tests\TestCase;

class SupplierAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_uses_document_values_and_only_approved_returns_with_exact_rounding(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Ana depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $otherSupplier = DB::table('suppliers')->insertGetId(['company_id' => $other, 'name' => 'Başka tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Cam şişe', 'vat_rate' => 20]);
        $fraction = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Parça', 'vat_rate' => 0]);
        $staff = $this->staff($company, ['stock.view', 'stock.purchases.create', 'stock.supplier_returns.create', 'suppliers.view']);
        $reviewer = $this->staff($company, ['stock.view', 'stock.supplier_returns.approve']);
        $viewer = $this->staff($company, ['suppliers.view', 'suppliers.account.view']);
        $account = route('suppliers.account', [$company, $supplier]);
        $this->actingAs($staff)->get($account)->assertForbidden();
        $this->actingAs($viewer)->get(route('suppliers.account', [$company, $otherSupplier]))->assertNotFound();
        $this->get($account)->assertOk()->assertSee('0,00 TL');
        $this->actingAs($staff)->post(route('stock.purchases.store', [$company, $warehouse]), [
            'supplier_id' => $supplier, 'document_number' => 'CARİ-001', 'document_date' => '29.11.2026', 'due_date' => '29.12.2026',
            'operation' => (string) Str::uuid(), 'lines' => [
                ['product_id' => $product, 'quantity' => 2, 'unit_price' => '10,50', 'unit_discount' => '0,50', 'unit_extra_cost' => '3'],
                ['product_id' => $fraction, 'quantity' => 2, 'unit_price' => '0,005'],
            ],
        ])->assertRedirect();
        $purchase = DB::table('stock_purchases')->value('id');
        $receipt = (int) DB::table('stock_movements')->where('product_id', $product)->value('id');
        $fractionReceipt = (int) DB::table('stock_movements')->where('product_id', $fraction)->value('id');
        $store = route('stock.supplier_returns.store', [$company, $warehouse, $purchase]);
        $decide = fn (int $id): string => route('stock.supplier_returns.decide', [$company, $warehouse, $purchase, $id]);
        $form = ['quantity' => 1, 'reason' => 'Tedarikçiye iade'];
        $this->post($store, $form + ['receipt_movement_id' => $receipt, 'operation' => (string) Str::uuid()])->assertRedirect();
        $id = DB::table('stock_supplier_returns')->value('id');
        $this->actingAs($viewer)->get($account)->assertOk()->assertSee('24,01 TL')->assertSee('CARİ-001')->assertSee('29.12.2026')->assertDontSee('Onaylı iade');
        $this->actingAs($reviewer)->post($decide($id), ['decision' => 'approved'])->assertRedirect();
        $this->post($decide($id), ['decision' => 'approved'])->assertRedirect();
        $this->assertDatabaseHas('stock_movements', ['direction' => 'out', 'product_id' => $product, 'cost' => 13]);
        $this->actingAs($viewer)->get($account)->assertOk()->assertSee('12,01 TL')->assertSee('−12,00')->assertSee('Onaylı iade')
            ->assertDontSee(route('stock.purchases.show', [$company, $warehouse, $purchase]));

        $this->actingAs($staff)->post($store, $form + ['receipt_movement_id' => $fractionReceipt, 'operation' => (string) Str::uuid()])->assertRedirect();
        $first = DB::table('stock_supplier_returns')->max('id');
        $this->post($store, $form + ['receipt_movement_id' => $fractionReceipt, 'operation' => (string) Str::uuid()])->assertRedirect();
        $second = DB::table('stock_supplier_returns')->max('id');
        $this->actingAs($reviewer)->post($decide($second), ['decision' => 'approved'])->assertRedirect();
        $this->post($decide($first), ['decision' => 'approved'])->assertRedirect();
        $this->actingAs($viewer)->get($account)->assertOk()->assertSee('12,00 TL')->assertSee('−0,01')->assertSee('−0,00');
        $this->get(route('suppliers.index', $company))->assertOk()->assertSee('Cari hesap');
    }

    public function test_payments_allocate_in_document_order_or_to_selected_purchase_and_preserve_advances(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Ürün', 'vat_rate' => 0]);
        $viewer = $this->staff($company, ['suppliers.view', 'suppliers.account.view']);
        $staff = $this->staff($company, ['suppliers.view', 'suppliers.account.view', 'suppliers.payments.create', 'suppliers.advances.apply',
            'stock.view', 'stock.purchases.create', 'stock.supplier_returns.create']);
        $reviewer = $this->staff($company, ['stock.view', 'stock.supplier_returns.approve']);
        $this->actingAs($staff);
        foreach (['YENİ' => '29.11.2026', 'ESKİ' => '28.11.2026'] as $number => $date) {
            $this->post(route('stock.purchases.store', [$company, $warehouse]), [
                'supplier_id' => $supplier, 'document_number' => $number, 'document_date' => $date,
                'operation' => (string) Str::uuid(),
                'lines' => [['product_id' => $product, 'quantity' => 10, 'unit_price' => '10']],
            ])->assertRedirect();
        }
        $old = DB::table('stock_purchases')->where('document_number', 'ESKİ')->value('id');
        $new = DB::table('stock_purchases')->where('document_number', 'YENİ')->value('id');
        $write = route('suppliers.payments.store', [$company, $supplier]);
        $account = route('suppliers.account', [$company, $supplier]);
        $payment = ['amount' => '125,50', 'payment_date' => '29.11.2026', 'method' => 'bank',
            'reference' => 'DEKONT-01', 'operation' => (string) Str::uuid()];
        $this->actingAs($viewer)->postJson($write, $payment)->assertForbidden();
        $this->actingAs($staff)->postJson($write, array_replace($payment, ['amount' => '0']))->assertUnprocessable();
        $this->postJson($write, $payment + ['purchase_id' => 999])->assertUnprocessable()->assertJsonValidationErrors('purchase_id');
        $this->post($write, $payment)->assertRedirect($account);
        $this->post($write, $payment)->assertRedirect($account);
        $this->postJson($write, array_replace($payment, ['amount' => '126']))->assertUnprocessable();
        $this->assertDatabaseCount('supplier_payments', 1);
        $paymentId = DB::table('supplier_payments')->value('id');
        $this->assertDatabaseHas('supplier_payment_allocations', ['payment_id' => $paymentId, 'purchase_id' => $old, 'amount_cents' => 10000]);
        $this->assertDatabaseHas('supplier_payment_allocations', ['payment_id' => $paymentId, 'purchase_id' => $new, 'amount_cents' => 2550]);
        $this->get($account)->assertOk()->assertSee('74,50 TL')->assertSee('DEKONT-01')->assertSee('Mahsup 25,50 TL');
        $this->post($write, array_replace($payment, ['amount' => '80', 'operation' => (string) Str::uuid(), 'purchase_id' => $new]))
            ->assertRedirect($account);
        $secondPayment = DB::table('supplier_payments')->max('id');
        $this->assertDatabaseHas('supplier_payment_allocations', ['payment_id' => $secondPayment, 'purchase_id' => $new, 'amount_cents' => 7450]);
        $response = $this->get($account)->assertOk()->assertSee('-5,50 TL');
        $this->assertSame('5.50', (string) $response->viewData('summary')['advance']);

        $receipt = DB::table('stock_purchase_lines')->where('purchase_id', $old)->value('movement_id');
        $this->post(route('stock.supplier_returns.store', [$company, $warehouse, $old]), [
            'receipt_movement_id' => $receipt, 'quantity' => 2, 'reason' => 'İade', 'operation' => (string) Str::uuid(),
        ])->assertRedirect();
        $returnId = DB::table('stock_supplier_returns')->value('id');
        $this->actingAs($reviewer)->post(route('stock.supplier_returns.decide', [$company, $warehouse, $old, $returnId]),
            ['decision' => 'approved'])->assertRedirect();
        $response = $this->actingAs($viewer)->get($account)->assertOk()->assertSee('-25,50 TL')->assertDontSee('Ödemeyi kaydet');
        $this->assertSame('25.50', (string) $response->viewData('summary')['advance']);
        $this->assertDatabaseCount('supplier_payment_allocations', 3);
        $this->assertDatabaseCount('stock_movements', 3);

        $advanceRoute = route('suppliers.advances.apply', [$company, $supplier]);
        $advance = ['advance_amount' => '6,50', 'advance_operation' => (string) Str::uuid(), 'advance_note' => 'Eski avans'];
        $this->postJson($advanceRoute, $advance)->assertForbidden();
        $this->actingAs($staff)->postJson($advanceRoute, $advance)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->post(route('stock.purchases.store', [$company, $warehouse]), [
            'supplier_id' => $supplier, 'document_number' => 'AVANS-BELGE', 'document_date' => '29.11.2026',
            'operation' => (string) Str::uuid(),
            'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price' => '10']],
        ])->assertRedirect();
        $third = DB::table('stock_purchases')->max('id');
        $this->get($account)->assertOk()->assertSee('Avansı mahsup et');
        $this->postJson($advanceRoute, array_replace($advance, ['advance_amount' => '26']))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson($advanceRoute, $advance + ['advance_purchase_id' => $old])
            ->assertUnprocessable()->assertJsonValidationErrors('purchase_id');
        $this->post($advanceRoute, $advance + ['advance_purchase_id' => $third])->assertRedirect($account);
        $this->post($advanceRoute, $advance + ['advance_purchase_id' => $third])->assertRedirect($account);
        $this->assertDatabaseCount('supplier_advance_applications', 1);
        $this->assertDatabaseHas('supplier_advance_allocations', ['purchase_id' => $third, 'amount_cents' => 650]);
        $this->post($advanceRoute, array_replace($advance, ['advance_amount' => '3,50', 'advance_operation' => (string) Str::uuid()]))
            ->assertRedirect($account);
        $response = $this->actingAs($viewer)->get($account)->assertOk()->assertSee('Avans mahsubu')->assertSee('Mahsup 6,50 TL');
        $summary = $response->viewData('summary');
        $this->assertSame('-15.50', (string) $summary['balance']);
        $this->assertSame('0.00', (string) $summary['open']);
        $this->assertSame('15.50', (string) $summary['advance']);
        $this->assertDatabaseCount('supplier_payments', 2);
        $this->assertDatabaseCount('stock_movements', 4);
    }

    public function test_supplier_payments_link_to_matching_treasury_accounts_atomically(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Diğer firma']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $foreign = DB::table('treasury_accounts')->insertGetId(['company_id' => $other, 'method' => 'bank', 'name' => 'Başka firma']);
        $viewer = $this->staff($company, ['treasury.view']);
        $staff = $this->staff($company, ['suppliers.view', 'suppliers.account.view', 'suppliers.payments.create',
            'treasury.view', 'treasury.accounts.create', 'treasury.payments.link']);
        $index = route('treasury.index', $company);
        $create = route('treasury.accounts.store', $company);
        $this->actingAs($viewer)->postJson($create, ['method' => 'cash', 'name' => 'Merkez'])->assertForbidden();
        $this->actingAs($staff)->post($create, ['method' => 'cash', 'name' => 'Merkez'])->assertRedirect($index);
        $this->postJson($create, ['method' => 'cash', 'name' => 'İkinci merkez'])->assertUnprocessable();
        $this->post($create, ['method' => 'bank', 'name' => 'Banka A'])->assertRedirect($index);
        $this->post($create, ['method' => 'bank', 'name' => 'Banka B'])->assertRedirect($index);
        $cash = DB::table('treasury_accounts')->where('company_id', $company)->where('method', 'cash')->value('id');
        $bank = DB::table('treasury_accounts')->where('company_id', $company)->where('name', 'Banka A')->value('id');
        $anotherBank = DB::table('treasury_accounts')->where('company_id', $company)->where('name', 'Banka B')->value('id');
        $store = route('suppliers.payments.store', [$company, $supplier]);
        $form = ['operation' => (string) Str::uuid(), 'amount' => '18,25', 'payment_date' => '29.11.2026', 'method' => 'bank',
            'reference' => 'BANKA-DEKONT'];
        foreach ([$cash, $foreign] as $invalid) {
            $this->postJson($store, $form + ['treasury_account_id' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('treasury_account_id');
        }
        $this->assertDatabaseCount('supplier_payments', 0);
        $this->post($store, $form + ['treasury_account_id' => $bank])->assertRedirect();
        $this->post($store, $form + ['treasury_account_id' => $bank])->assertRedirect();
        $this->assertDatabaseCount('supplier_payment_treasury_links', 1);
        $bankPayment = DB::table('supplier_payments')->value('id');
        $this->assertDatabaseHas('supplier_payment_treasury_links', ['payment_id' => $bankPayment, 'account_id' => $bank]);
        $this->postJson(route('treasury.payments.link', [$company, $bankPayment]), ['treasury_account_id' => $anotherBank])->assertUnprocessable();

        $this->post($store, array_replace($form, ['operation' => (string) Str::uuid(), 'method' => 'cash', 'reference' => 'ESKİ-KAYIT']))->assertRedirect();
        $pending = DB::table('supplier_payments')->max('id');
        $link = route('treasury.payments.link', [$company, $pending]);
        $unassigned = route('treasury.index', ['company' => $company, 'eslesmemis' => 1]);
        $this->get($unassigned)->assertOk()->assertSee('ESKİ-KAYIT')->assertDontSee('BANKA-DEKONT');
        $this->actingAs($viewer)->postJson($link, ['treasury_account_id' => $cash])->assertForbidden();
        $this->actingAs($staff)->post($link, ['treasury_account_id' => $cash])->assertRedirect($index);
        $this->post($link, ['treasury_account_id' => $cash])->assertRedirect($index);
        $this->assertDatabaseCount('supplier_payments', 2);
        $this->assertDatabaseCount('supplier_payment_treasury_links', 2);
        $this->get($unassigned)->assertOk()->assertDontSee('ESKİ-KAYIT');
        $this->get(route('treasury.index', ['company' => $company, 'hesap' => $bank]))
            ->assertOk()->assertSee('18,25')->assertSee('BANKA-DEKONT')->assertDontSee('ESKİ-KAYIT');
    }

    public function test_opening_debt_and_credit_affect_supplier_account_without_creating_cash_movements(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-29 16:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $debt = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Borçlu hesap']);
        $credit = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Alacaklı hesap']);
        $account = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Merkez']);
        $staff = $this->staff($company, ['suppliers.view', 'suppliers.account.view', 'suppliers.openings.create', 'suppliers.payments.create', 'treasury.payments.link']);
        $viewer = $this->staff($company, ['suppliers.view', 'suppliers.account.view']);
        $open = route('suppliers.openings.store', [$company, $debt]);
        $form = ['opening_operation' => (string) Str::uuid(), 'opening_amount' => '100,50', 'opening_date' => '28.11.2026',
            'opening_side' => 'debt', 'opening_reason' => 'Önceki sistemden devir'];
        $this->actingAs($viewer)->postJson($open, $form)->assertForbidden();
        $this->actingAs($staff)->post($open, $form)->assertRedirect();
        $this->post($open, $form)->assertRedirect();
        $this->postJson($open, array_replace($form, ['opening_operation' => (string) Str::uuid()]))->assertUnprocessable();
        $this->post(route('suppliers.openings.store', [$company, $credit]), array_replace($form, [
            'opening_operation' => (string) Str::uuid(), 'opening_side' => 'credit', 'opening_amount' => '21,75',
        ]))->assertRedirect();
        $this->assertDatabaseCount('supplier_opening_balances', 2);
        $this->assertSame('0', (string) app(Treasury::class)->balance($company, $account));
        $this->get(route('suppliers.account', [$company, $debt]))->assertOk()->assertSee('Kalan açılış borcu 100,50 TL')->assertSee('Önceki sistemden devir');
        $response = $this->get(route('suppliers.account', [$company, $credit]))->assertOk()->assertSee('Açılış alacağı');
        $this->assertSame('-21.75', (string) $response->viewData('summary')['balance']);
        $this->assertSame('21.75', (string) $response->viewData('summary')['advance']);

        $this->post(route('suppliers.payments.store', [$company, $debt]), [
            'operation' => (string) Str::uuid(), 'amount' => '40,20', 'payment_date' => '29.11.2026',
            'method' => 'cash', 'treasury_account_id' => $account,
        ])->assertRedirect();
        $this->assertDatabaseHas('supplier_payments', ['supplier_id' => $debt, 'opening_allocation_cents' => 4020]);
        $this->get(route('suppliers.account', [$company, $debt]))->assertOk()->assertSee('Kalan açılış borcu 60,30 TL')->assertSee('Mahsup 40,20 TL');
        $this->assertSame('-4020', (string) app(Treasury::class)->balance($company, $account));
    }

    public function test_opening_import_is_atomic_and_approved_correction_preserves_original(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-29 16:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $first = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Birinci']);
        $second = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'İkinci']);
        $permissions = ['suppliers.view', 'suppliers.account.view', 'suppliers.openings.create', 'suppliers.openings.correct', 'suppliers.openings.approve'];
        $writer = $this->staff($company, $permissions);
        $manager = $this->staff($company, $permissions);
        $viewer = $this->staff($company, ['suppliers.view', 'suppliers.account.view']);
        $import = route('suppliers.openings.import', $company);
        $preview = route('suppliers.openings.preview', $company);
        $commit = route('suppliers.openings.commit', $company);
        $template = $this->actingAs($writer)->get(route('suppliers.openings.template', $company))->assertDownload()->streamedContent();
        $this->actingAs($viewer)->get($import)->assertForbidden();
        $this->actingAs($writer)->post($preview, ['file' => UploadedFile::fake()->createWithContent('hatali.csv',
            $template."{$first};Borç;100;01.10.2026;Devir\n{$first};Alacak;20;01.10.2026;Tekrar\n")])->assertRedirect($import);
        $this->get($import)->assertOk()->assertSee('birden fazla kez')->assertDontSee('Aktarımı onayla');
        $this->assertDatabaseCount('supplier_opening_balances', 0);

        $rows = $template."{$first};Borç;100;01.10.2026;Devir\n{$second};Alacak;20;01.11.2026;Devir\n";
        $this->post($preview, ['file' => UploadedFile::fake()->createWithContent('acilis.csv', $rows)])->assertRedirect($import);
        $token = $this->get($import)->assertOk()->assertSee('Aktarımı onayla')->viewData('preview')['token'];
        app(Treasury::class)->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $manager);
        $this->postJson($commit, ['token' => $token])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('supplier_opening_balances', 0);

        $file = ImportWorkbook::update($template, [$first, 'Borç', '100,50', '01/10/2026', 'Excel devri']);
        $this->post($preview, ['file' => $file])->assertRedirect($import);
        $token = $this->get($import)->assertOk()->assertSee('Excel devri')->viewData('preview')['token'];
        $this->post($commit, ['token' => $token])->assertRedirect($import);
        $this->postJson($commit, ['token' => $token])->assertUnprocessable();
        $this->assertDatabaseHas('supplier_opening_balances', ['supplier_id' => $first, 'signed_cents' => 10050]);
        $account = route('suppliers.account', [$company, $first]);
        $list = route('suppliers.openings.corrections', [$company, $first]);
        $store = route('suppliers.openings.corrections.store', [$company, $first]);
        $form = ['operation' => (string) Str::uuid(), 'target' => '-25,75', 'reason' => 'Mutabakat düzeltmesi'];
        $this->post($store, $form)->assertRedirect($list);
        $this->post($store, $form)->assertRedirect($list);
        $this->get($list)->assertOk()->assertSee('Onay bekliyor');
        $this->get($account)->assertOk()->assertSee('Kalan açılış borcu 100,50 TL');
        $id = DB::table('supplier_opening_corrections')->value('id');
        $decide = route('suppliers.openings.corrections.decide', [$company, $first, $id]);
        $this->postJson($decide, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($manager)->post($decide, ['decision' => 'approved'])->assertRedirect($list);
        $this->post($decide, ['decision' => 'approved'])->assertRedirect($list);
        $response = $this->get($account)->assertOk()->assertSee('Açılış düzeltmesi')->assertSee('-126,25');
        $this->assertSame('-25.75', (string) $response->viewData('summary')['balance']);
        $this->assertSame('25.75', (string) $response->viewData('summary')['advance']);
        $this->assertDatabaseHas('supplier_opening_balances', ['supplier_id' => $first, 'signed_cents' => 10050]);
        $this->assertDatabaseCount('supplier_opening_corrections', 1);
        $this->assertDatabaseCount('treasury_movements', 0);
    }

    private function staff(int $company, array $permissions): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Profil '.$user->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        foreach ($permissions as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
