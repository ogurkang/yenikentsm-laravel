<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockSupplierReturnTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_return_requires_approval_and_checks_document_and_fifo_stock_at_decision(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Ana depo']);
        $another = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'İkinci depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Cam şişe', 'vat_rate' => 20]);
        $ledger = app(StockLedger::class);
        $earlier = $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 1, '10');
        $writer = $this->staff($company, ['stock.view', 'stock.purchases.create', 'stock.supplier_returns.create', 'stock.supplier_returns.approve']);
        $manager = $this->staff($company, ['stock.view', 'stock.supplier_returns.approve']);
        $viewer = $this->staff($company, ['stock.view']);
        $this->actingAs($writer)->post(route('stock.purchases.store', [$company, $warehouse]), [
            'supplier_id' => $supplier, 'document_number' => 'BELGE-01', 'document_date' => '29.11.2026',
            'operation' => (string) Str::uuid(), 'lines' => [['product_id' => $product, 'quantity' => 5, 'unit_price' => '12']],
        ])->assertRedirect();
        $purchase = DB::table('stock_purchases')->value('id');
        $receipt = DB::table('stock_purchase_lines')->value('movement_id');
        $index = route('stock.supplier_returns.index', [$company, $warehouse, $purchase]);
        $store = route('stock.supplier_returns.store', [$company, $warehouse, $purchase]);
        $decide = fn (int $id): string => route('stock.supplier_returns.decide', [$company, $warehouse, $purchase, $id]);
        $form = ['receipt_movement_id' => $receipt, 'quantity' => 3, 'reason' => 'Tedarikçiye geri gönderildi.', 'operation' => (string) Str::uuid()];
        $this->actingAs($viewer)->postJson($store, $form)->assertForbidden();
        $this->actingAs($writer)->postJson($store, array_replace($form, ['receipt_movement_id' => $earlier['id']]))->assertUnprocessable();
        $this->postJson($store, array_replace($form, ['quantity' => 6]))->assertUnprocessable();
        $this->post($store, $form)->assertRedirect($index);
        $this->post($store, $form)->assertRedirect($index);
        $id = DB::table('stock_supplier_returns')->value('id');
        $this->post($store, array_replace($form, ['operation' => (string) Str::uuid()]))->assertRedirect($index);
        $competing = DB::table('stock_supplier_returns')->max('id');
        $this->assertDatabaseCount('stock_supplier_returns', 2);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->get($index)->assertOk()->assertSee('Onay bekliyor')->assertSee('Belgeden kalan 5 adet');
        $this->postJson($decide($id), ['decision' => 'approved'])->assertForbidden()
            ->assertJsonPath('message', 'Kendi iade talebinizi onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
        $this->actingAs($viewer)->postJson($decide($id), ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($manager)->post($decide($id), ['decision' => 'approved'])->assertRedirect($index);
        $this->post($decide($id), ['decision' => 'approved'])->assertRedirect($index);
        $this->postJson($decide($competing), ['decision' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->postJson($decide($competing), ['decision' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('decision_reason');
        $this->post($decide($competing), ['decision' => 'rejected', 'decision_reason' => 'Belge miktarı aşılıyor.'])->assertRedirect($index);
        $this->assertDatabaseCount('stock_movements', 3);
        $movement = DB::table('stock_supplier_returns')->where('id', $id)->value('movement_id');
        $this->assertDatabaseHas('stock_movements', ['id' => $movement, 'direction' => 'out', 'quantity' => 3, 'cost' => 34]);
        $this->assertDatabaseHas('stock_allocations', ['issue_id' => $movement, 'receipt_id' => $earlier['id'], 'quantity' => 1]);
        $this->get($index)->assertOk()->assertSee('FIFO 34')->assertSee('Reddedildi')->assertSee($manager->name);
        $this->get(route('stock.show', [$company, $warehouse]))->assertOk()->assertSee('Tedarikçi iadesi · Sıra No');
        $this->get(route('stock.supplier_returns.index', [$company, $another, $purchase]))->assertNotFound();

        $this->actingAs($writer)->post($store, array_replace($form, ['quantity' => 2, 'operation' => (string) Str::uuid()]))->assertRedirect($index);
        $last = DB::table('stock_supplier_returns')->max('id');
        $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 2);
        $this->actingAs($manager)->postJson($decide($last), ['decision' => 'approved'])->assertUnprocessable()
            ->assertJsonPath('errors.quantity.0', 'İadeyi onaylamak için depoda yeterli stok yok.');
        $this->assertDatabaseHas('stock_supplier_returns', ['id' => $last, 'decision' => null, 'movement_id' => null]);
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
