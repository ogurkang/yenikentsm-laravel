<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StockLedger;
use App\Support\StockShortages;
use App\Support\StockThresholds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockThresholdTest extends TestCase
{
    use RefreshDatabase;

    public function test_thresholds_track_warehouse_and_company_stock_with_read_only_history(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Diğer firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Ana depo']);
        $destination = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'İkinci depo']);
        $foreignWarehouse = DB::table('warehouses')->insertGetId(['company_id' => $other, 'name' => 'Başka depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $foreignSupplier = DB::table('suppliers')->insertGetId(['company_id' => $other, 'name' => 'Başka tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Cam şişe', 'vat_rate' => 0]);
        $foreignProduct = DB::table('products')->insertGetId(['company_id' => $other, 'supplier_id' => $foreignSupplier, 'name' => 'Başka ürün', 'vat_rate' => 0]);
        $viewer = $this->staff($company, ['stock.view']);
        $editor = $this->staff($company, ['management.view', 'stock.view', 'stock.thresholds.update']);
        $companyWrite = route('stock.thresholds.company.update', $company);
        $warehouseWrite = route('stock.thresholds.warehouse.update', [$company, $warehouse]);
        $data = ['product_id' => $product, 'threshold' => 5];
        $this->actingAs($viewer)->postJson($companyWrite, $data)->assertForbidden();
        $this->actingAs($editor)->postJson($companyWrite, array_replace($data, ['product_id' => $foreignProduct]))->assertUnprocessable();
        $this->get(route('stock.thresholds.warehouse', [$company, $foreignWarehouse]))->assertNotFound();
        $this->post($companyWrite, $data)->assertRedirect();
        $this->post($companyWrite, $data)->assertRedirect();
        $this->post($warehouseWrite, $data)->assertRedirect();
        $this->assertDatabaseCount('stock_threshold_history', 2);

        $thresholds = app(StockThresholds::class);
        $ledger = app(StockLedger::class);
        $dashboard = route('management.dashboard', $company);
        $warehouseView = route('stock.show', [$company, $warehouse]);
        $companyView = route('stock.thresholds.company', ['company' => $company, 'kritik' => 1]);
        $this->get($dashboard)->assertOk()->assertSee('İşletme genelinde 1 ürün kritik stok seviyesinde.');
        $this->get($companyView)->assertOk()->assertSee('Cam şişe');
        $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 8, '10');
        $this->get($companyView)->assertOk()->assertDontSee('Cam şişe');
        $this->get($warehouseView)->assertOk()->assertDontSee('kritik stok seviyesinde');

        $ledger->transfer($company, $warehouse, $destination, $product, (string) Str::uuid(), 3, $editor->id);
        $this->assertSame(0, $thresholds->alertCount($company));
        $this->get($warehouseView)->assertOk()->assertSee('Bu depoda 1 ürün kritik stok seviyesinde.');
        $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 3);
        $this->get($dashboard)->assertOk()->assertSee('İşletme genelinde 1 ürün kritik stok seviyesinde.');

        $shortages = app(StockShortages::class);
        $shortages->submit($company, $warehouse, $product, (string) Str::uuid(), 4, 'Fiziksel çıkış', $viewer->id);
        $request = DB::table('stock_shortage_requests')->value('id');
        $shortages->decide($company, $request, 'approved', $editor->id);
        $balance = $thresholds->configured($company, $warehouse)->first();
        $this->assertSame(-2, (int) $balance->available_quantity);
        $this->assertSame(1, (int) $thresholds->configured($company)->first()->available_quantity);
        $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 2, '12');
        $ledger->settleShortage($company, $request, $editor->id);
        $this->assertSame(0, (int) $thresholds->configured($company, $warehouse)->first()->available_quantity);

        $this->post($warehouseWrite, array_replace($data, ['threshold' => 0]))->assertRedirect();
        $this->assertSame(1, $thresholds->alertCount($company, $warehouse));
        $this->post($warehouseWrite, array_replace($data, ['threshold' => null]))->assertRedirect();
        $this->assertSame(0, $thresholds->alertCount($company, $warehouse));
        $history = route('stock.thresholds.warehouse', ['company' => $company, 'warehouse' => $warehouse, 'gecmis' => $product]);
        $this->actingAs($viewer)->get($history)->assertOk()->assertSee('5 → 0')->assertSee('0 → Eşik yok')->assertSee($editor->name)
            ->assertDontSee('Eşiği kaydet');
        $this->assertDatabaseCount('stock_threshold_history', 4);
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
