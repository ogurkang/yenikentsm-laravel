<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockLossTest extends TestCase
{
    use RefreshDatabase;

    public function test_damage_and_waste_are_audited_fifo_issues_and_require_permission(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Ana Depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Cam şişe', 'vat_rate' => 0]);
        $writer = $this->staff($company, ['stock.view', 'stock.losses.create']);
        $viewer = $this->staff($company, ['stock.view', 'stock.issues.create']);
        $ledger = app(StockLedger::class);
        $first = $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 2, '10');
        $second = $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 3, '12');
        $show = route('stock.show', [$company, $warehouse]);
        $record = route('stock.record', [$company, $warehouse]);
        $damage = ['product_id' => $product, 'quantity' => 3, 'operation' => (string) Str::uuid(), 'direction' => 'damage', 'loss_reason' => 'Şişeler kırıldı.'];
        $this->actingAs($viewer)->postJson($record, $damage)->assertForbidden();
        $this->actingAs($writer)->postJson($record, array_replace($damage, ['loss_reason' => '  ']))
            ->assertUnprocessable()->assertJsonValidationErrors('loss_reason');
        $this->postJson($record, array_replace($damage, ['quantity' => 6]))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('stock_movements', 2);

        $this->post($record, $damage)->assertRedirect($show);
        $this->post($record, $damage)->assertRedirect($show);
        $this->postJson($record, array_replace($damage, ['loss_reason' => 'Farklı gerekçe']))->assertUnprocessable();
        $this->actingAs($viewer)->postJson($record, array_replace($damage, ['direction' => 'out']))->assertUnprocessable();
        $issue = DB::table('stock_movements')->where('loss_type', 'damage')->value('id');
        $this->assertDatabaseHas('stock_movements', ['id' => $issue, 'direction' => 'out', 'cost' => 32, 'loss_actor_id' => $writer->id]);
        $this->assertDatabaseHas('stock_allocations', ['issue_id' => $issue, 'receipt_id' => $first['id'], 'quantity' => 2]);
        $this->assertDatabaseHas('stock_allocations', ['issue_id' => $issue, 'receipt_id' => $second['id'], 'quantity' => 1]);

        $waste = array_replace($damage, ['quantity' => 1, 'operation' => (string) Str::uuid(), 'direction' => 'waste', 'loss_reason' => 'Ürün sızdırdı.']);
        $this->actingAs($writer)->post($record, $waste)->assertRedirect($show);
        $this->assertDatabaseHas('stock_movements', ['loss_type' => 'waste', 'cost' => 12, 'loss_reason' => $waste['loss_reason']]);
        $this->assertDatabaseCount('stock_movements', 4);
        $this->assertSame(1, $ledger->availableQuantity($company, $warehouse, $product));
        $this->actingAs($viewer)->get($show)->assertOk()->assertSee('İşlem geçmişi')
            ->assertSee($damage['loss_reason'])->assertSee($waste['loss_reason'])->assertSee($writer->name);
        $this->patch($record, $damage)->assertMethodNotAllowed();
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
