<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StockLedger;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockShortageTest extends TestCase
{
    use RefreshDatabase;

    public function test_shortage_needs_independent_approval_and_waits_for_exact_fifo_cost(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Ürün', 'vat_rate' => 0]);
        $requester = $this->staff($company, 'admin');
        $reviewer = $this->staff($company, 'admin');
        $accountant = $this->staff($company, 'accounting');
        $owner = $this->staff($company, 'admin', true);
        $ledger = app(StockLedger::class);
        $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 2, '10');

        $index = route('stock.shortages.index', $company);
        $store = route('stock.shortages.store', [$company, $warehouse]);
        $form = ['product_id' => $product, 'quantity' => 3, 'shortage_operation' => (string) Str::uuid(), 'shortage_reason' => 'Fiilî çıkış gerçekleşti.'];
        $this->actingAs($requester)->postJson($store, array_replace($form, ['shortage_reason' => '']))
            ->assertUnprocessable()->assertJsonValidationErrors('shortage_reason');
        $this->postJson($store, array_replace($form, ['quantity' => 2]))->assertUnprocessable();
        $this->post($store, $form)->assertRedirect($index);
        $this->post($store, $form)->assertRedirect($index);
        $this->assertDatabaseCount('stock_shortage_requests', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertSame(2, $ledger->availableQuantity($company, $warehouse, $product));
        $this->get($index)->assertOk()->assertSee('Onay bekliyor')->assertSee($form['shortage_reason']);

        $shortage = DB::table('stock_shortage_requests')->value('id');
        $decide = route('stock.shortages.decide', [$company, $shortage]);
        $settle = route('stock.shortages.settle', [$company, $shortage]);
        $this->postJson($decide, ['decision' => 'approved'])->assertForbidden()->assertJsonPath('message', 'Kendi eksi stok talebinizi onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
        $this->actingAs($accountant)->postJson($decide, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($reviewer)->post($decide, ['decision' => 'approved'])->assertRedirect($index);
        $this->postJson($decide, ['decision' => 'rejected'])->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertSame(-1, $ledger->availableQuantity($company, $warehouse, $product));
        $this->postJson($settle)->assertUnprocessable()->assertJsonValidationErrors('shortage');

        $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 1, '12');
        try {
            $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 1);
            $this->fail('Stock already committed to an approved shortage was available again.');
        } catch (DomainException $exception) {
            $this->assertSame('Insufficient stock for FIFO allocation.', $exception->getMessage());
        }
        $this->post($settle)->assertRedirect($index);
        $this->post($settle)->assertRedirect($index);
        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertSame(0, $ledger->availableQuantity($company, $warehouse, $product));
        $this->get($index)->assertOk()->assertSee('Kesinleşti · 32')->assertSee($reviewer->name);

        $this->actingAs($owner)->post($store, array_replace($form, ['shortage_operation' => (string) Str::uuid()]))->assertRedirect($index);
        $ownerRequest = DB::table('stock_shortage_requests')->where('requested_by', $owner->id)->value('id');
        $this->post(route('stock.shortages.decide', [$company, $ownerRequest]), ['decision' => 'approved'])->assertRedirect($index);
        $this->assertDatabaseHas('stock_shortage_requests', ['id' => $ownerRequest, 'decision' => 'approved', 'decided_by' => $owner->id]);

        $this->actingAs($requester)->post($store, array_replace($form, ['shortage_operation' => (string) Str::uuid()]))->assertRedirect($index);
        $last = DB::table('stock_shortage_requests')->max('id');
        $this->actingAs($reviewer)->post(route('stock.shortages.decide', [$company, $last]), ['decision' => 'rejected'])->assertRedirect($index);
        $this->postJson(route('stock.shortages.settle', [$company, $last]))->assertUnprocessable();
        $this->assertSame(-3, $ledger->availableQuantity($company, $warehouse, $product));
        $this->assertDatabaseCount('stock_movements', 3);
    }

    private function staff(int $company, string $role, bool $owner = false): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id, 'is_owner' => $owner]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => $role, 'name' => 'Profil '.$user->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        foreach (['stock.view', 'stock.issues.create', 'stock.shortages.approve'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
