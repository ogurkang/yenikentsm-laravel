<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_count_differences_require_approval_and_reconcile_the_current_ledger_once(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Ana Depo']);
        $otherWarehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'İkinci Depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Ürün', 'vat_rate' => 0]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Sayım']);
        $counter = $this->staff($company, $profile);
        $reviewer = $this->staff($company, $profile);
        foreach (['stock.view', 'stock.counts.create', 'stock.counts.approve'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $ledger = app(StockLedger::class);
        $receive = fn (int $quantity, string $cost): array => $ledger->record($company, $warehouse, $product, (string) Str::uuid(), $quantity, $cost);
        $receive(2, '10');
        $receive(3, '12');
        $index = route('stock.counts.index', [$company, $warehouse]);
        $store = route('stock.counts.store', [$company, $warehouse]);
        $form = ['product_id' => $product, 'counted_quantity' => 2, 'operation' => (string) Str::uuid()];
        $this->actingAs($counter)->postJson($store, $form)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $form['reason'] = 'Ambalajı hasarlı ürünler ayrıldı.';
        $this->post($store, $form)->assertRedirect($index);
        $this->post($store, $form)->assertRedirect($index);
        $this->assertDatabaseCount('stock_counts', 1);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertSame(5, $ledger->availableQuantity($company, $warehouse, $product));
        $id = DB::table('stock_counts')->value('id');
        $decide = route('stock.counts.decide', [$company, $warehouse, $id]);
        $this->postJson($decide, ['decision' => 'approved'])->assertForbidden()->assertJsonPath('message', 'Kendi sayım farkınızı onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
        $this->actingAs($reviewer)->postJson(route('stock.counts.decide', [$company, $otherWarehouse, $id]), ['decision' => 'approved'])->assertNotFound();
        $this->post($decide, ['decision' => 'approved'])->assertRedirect($index);
        $this->post($decide, ['decision' => 'approved'])->assertRedirect($index);
        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertDatabaseHas('stock_movements', ['direction' => 'out', 'quantity' => 3, 'cost' => 32]);
        $this->assertSame(2, $ledger->availableQuantity($company, $warehouse, $product));
        $this->get($index)->assertOk()->assertSee('Onaylandı · 32')->assertSee($reviewer->name);
        $this->get(route('stock.show', [$company, $warehouse]))->assertOk()->assertSee('Sayım eksiği');

        $this->actingAs($counter)->post($store, array_replace($form, ['counted_quantity' => 4, 'operation' => (string) Str::uuid()]))->assertRedirect($index);
        $id = DB::table('stock_counts')->max('id');
        $stale = route('stock.counts.decide', [$company, $warehouse, $id]);
        $receive(1, '14');
        $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 1);
        $this->assertSame(2, $ledger->availableQuantity($company, $warehouse, $product));
        $this->actingAs($reviewer)->postJson($stale, ['decision' => 'approved', 'unit_cost' => '13'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertDatabaseHas('stock_counts', ['id' => $id, 'decision' => null, 'movement_id' => null]);
        $this->postJson($stale, ['decision' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('decision_reason');
        $this->post($stale, ['decision' => 'rejected', 'decision_reason' => 'Stok hareketinden sonra yeniden sayıldı.'])->assertRedirect($index);

        $this->actingAs($counter)->post($store, array_replace($form, ['counted_quantity' => 4, 'operation' => (string) Str::uuid()]))->assertRedirect($index);
        $latest = route('stock.counts.decide', [$company, $warehouse, DB::table('stock_counts')->max('id')]);
        $this->actingAs($reviewer)->postJson($latest, ['decision' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('unit_cost');
        $this->post($latest, ['decision' => 'approved', 'unit_cost' => '13,50'])->assertRedirect($index);
        $this->postJson($latest, ['decision' => 'approved', 'unit_cost' => '99'])->assertUnprocessable();
        $this->assertDatabaseHas('stock_movements', ['direction' => 'in', 'quantity' => 2, 'cost' => 27]);
        $this->assertSame(4, $ledger->availableQuantity($company, $warehouse, $product));

        $this->actingAs($counter)->post($store, array_replace($form, ['counted_quantity' => 4, 'operation' => (string) Str::uuid(), 'reason' => null]))->assertRedirect($index);
        $this->get($index)->assertOk()->assertSee('Fark yok');
        $this->assertDatabaseCount('stock_movements', 6);
    }

    private function staff(int $company, int $profile): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);

        return $user;
    }
}
