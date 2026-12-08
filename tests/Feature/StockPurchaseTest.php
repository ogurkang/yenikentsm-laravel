<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockPurchaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_posts_all_lines_atomically_and_preserves_auditable_fifo_cost(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Ana depo']);
        $secondWarehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'İkinci depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $otherSupplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Başka tedarikçi']);
        $product = $this->product($company, $supplier, 'Cam şişe');
        $second = $this->product($company, $supplier, 'Plastik şişe');
        $wrong = $this->product($company, $otherSupplier, 'Başka ürün');
        $writer = $this->staff($company, ['stock.view', 'stock.purchases.create']);
        $viewer = $this->staff($company, ['stock.view', 'stock.receipts.create']);
        $store = route('stock.purchases.store', [$company, $warehouse]);
        $index = route('stock.purchases.index', [$company, $warehouse]);
        $form = [
            'supplier_id' => $supplier, 'document_number' => 'BELGE-001', 'document_date' => '29.11.2026',
            'due_date' => '29.12.2026', 'operation' => (string) Str::uuid(),
            'lines' => [
                ['product_id' => $product, 'quantity' => 3, 'unit_price' => '10,50', 'unit_discount' => '1', 'unit_extra_cost' => '0,25'],
                ['product_id' => $second, 'quantity' => 5, 'unit_price' => '4'],
            ],
        ];
        $this->actingAs($viewer)->postJson($store, $form)->assertForbidden();
        $bad = $form;
        $bad['lines'][1]['product_id'] = $wrong;
        $this->actingAs($writer)->postJson($store, $bad)->assertUnprocessable()->assertJsonValidationErrors('lines.1.product_id');
        $bad = $form;
        $bad['lines'][1]['unit_discount'] = '5';
        $this->postJson($store, $bad)->assertUnprocessable()->assertJsonValidationErrors('lines.1.unit_discount');
        $this->assertDatabaseCount('stock_purchases', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('stock_layers', 0);
        $this->get($index)->assertOk()->assertSee('Mal alımını kaydet');

        $this->post($store, $form)->assertRedirect();
        $id = DB::table('stock_purchases')->value('id');
        $detail = route('stock.purchases.show', [$company, $warehouse, $id]);
        $this->post($store, $form)->assertRedirect($detail);
        $this->postJson($store, array_replace($form, ['operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('document_number');
        $this->postJson($store, array_replace($form, ['due_date' => '01.01.2027']))->assertUnprocessable();
        $this->assertDatabaseCount('stock_purchases', 1);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseHas('stock_purchases', ['id' => $id, 'actor_id' => $writer->id, 'due_date' => '2026-12-29']);
        $this->assertDatabaseHas('stock_purchase_lines', ['purchase_id' => $id, 'vat_rate' => 20, 'unit_discount' => 1, 'unit_extra_cost' => 0.25]);
        $this->actingAs($viewer)->get($detail)->assertOk()->assertSee('BELGE-001')->assertSee('29,25')->assertSee($writer->name);
        $this->get(route('stock.purchases.show', [$company, $secondWarehouse, $id]))->assertNotFound();
        $this->get(route('stock.show', [$company, $warehouse]))->assertOk()->assertSee('Mal alımı · Sıra No');
        $this->patch($detail, $form)->assertMethodNotAllowed();
        $ledger = app(StockLedger::class);
        $this->assertSame(5, $ledger->availableQuantity($company, $warehouse, $second));
        $issue = $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 2);
        $this->assertSame('19.500000', $issue['cost']);
    }

    private function product(int $company, int $supplier, string $name): int
    {
        return DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => $name, 'vat_rate' => 20]);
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
