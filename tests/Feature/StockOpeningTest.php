<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockOpeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_creates_the_first_fifo_layer_and_keeps_its_audit_history(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Ana Depo']);
        $secondWarehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'İkinci Depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Cam şişe', 'vat_rate' => 0]);
        $writer = $this->staff($company, ['stock.view', 'stock.openings.create']);
        $viewer = $this->staff($company, ['stock.view', 'stock.receipts.create']);
        $ledger = app(StockLedger::class);
        $show = route('stock.show', [$company, $warehouse]);
        $record = route('stock.record', [$company, $warehouse]);
        $opening = ['product_id' => $product, 'quantity' => 2, 'operation' => (string) Str::uuid(),
            'direction' => 'opening', 'unit_cost' => '10,25', 'opening_note' => 'İlk fiilî depo sayımı.'];

        $this->actingAs($viewer)->postJson($record, $opening)->assertForbidden();
        $this->actingAs($writer)->postJson($record, array_replace($opening, ['unit_cost' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('unit_cost');
        $this->post($record, $opening)->assertRedirect($show);
        $this->post($record, $opening)->assertRedirect($show);
        $this->postJson($record, array_replace($opening, ['operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonPath('errors.quantity.0', 'Bu ürün için depoda stok geçmişi var. Düzeltme gerekiyorsa depo sayımı kaydedip farkı yönetici onayına gönderin.');
        $this->postJson($record, array_replace($opening, ['opening_note' => 'Farklı not']))->assertUnprocessable();
        $this->actingAs($viewer)->postJson($record, array_replace($opening, ['direction' => 'in']))->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_movements', ['is_opening' => true, 'direction' => 'in', 'cost' => 20.5, 'opening_actor_id' => $writer->id]);
        $openingId = DB::table('stock_movements')->value('id');

        $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 3, '12');
        $issue = $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 3);
        $this->assertSame('32.500000', $issue['cost']);
        $this->assertDatabaseHas('stock_allocations', ['issue_id' => $issue['id'], 'receipt_id' => $openingId, 'quantity' => 2]);
        $this->get($show)->assertOk()->assertSee('İşlem geçmişi')->assertSee($opening['opening_note'])->assertSee($writer->name);

        $ledger->record($company, $secondWarehouse, $product, (string) Str::uuid(), 1, '12');
        $ledger->record($company, $secondWarehouse, $product, (string) Str::uuid(), 1);
        $this->assertSame(0, $ledger->availableQuantity($company, $secondWarehouse, $product));
        $this->actingAs($writer)->postJson(route('stock.record', [$company, $secondWarehouse]), array_replace($opening, ['operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('stock_movements', 5);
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
