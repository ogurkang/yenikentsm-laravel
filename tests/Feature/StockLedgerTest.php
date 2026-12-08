<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StockLedger;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_movement_records_exact_fifo_cost_and_can_be_retried(): void
    {
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Diğer Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Ana Depo']);
        $foreignWarehouse = DB::table('warehouses')->insertGetId(['company_id' => $other, 'name' => 'Ana Depo']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'supplier_id' => $supplier, 'name' => 'Ürün', 'vat_rate' => 0]);
        $ledger = app(StockLedger::class);

        $receipt = (string) Str::uuid();
        $first = $ledger->record($company, $warehouse, $product, $receipt, 5, '10.00');
        $this->assertSame($first, $ledger->record($company, $warehouse, $product, $receipt, 5, '10'));
        $second = $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 5, '12');
        $issueKey = (string) Str::uuid();
        $issue = $ledger->record($company, $warehouse, $product, $issueKey, 7);

        $this->assertSame('74.000000', $issue['cost']);
        $this->assertSame($issue, $ledger->record($company, $warehouse, $product, $issueKey, 7));
        $this->assertDatabaseHas('stock_allocations', ['issue_id' => $issue['id'], 'receipt_id' => $first['id'], 'quantity' => 5]);
        $this->assertDatabaseHas('stock_allocations', ['issue_id' => $issue['id'], 'receipt_id' => $second['id'], 'quantity' => 2]);
        $this->assertDatabaseHas('stock_layers', ['receipt_id' => $second['id'], 'remaining' => 3]);

        foreach ([
            [$warehouse, (string) Str::uuid(), 4, 'Insufficient stock for FIFO allocation.'],
            [$foreignWarehouse, (string) Str::uuid(), 1, 'Warehouse or product is outside the company.'],
            [$warehouse, $issueKey, 6, 'Stock operation was already used with different details.'],
        ] as [$place, $key, $quantity, $message]) {
            try {
                $ledger->record($company, $place, $product, $key, $quantity);
                $this->fail('Invalid movement was accepted.');
            } catch (DomainException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }

        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertDatabaseCount('stock_allocations', 2);
        $this->assertDatabaseHas('stock_layers', ['receipt_id' => $second['id'], 'remaining' => 3]);

        $this->withoutVite();
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Stok']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        foreach (['stock.view', 'stock.warehouses.create', 'stock.receipts.create'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $this->actingAs($user)->get(route('stock.index', $company))->assertOk()->assertSee('Ana Depo');
        $this->get(route('stock.show', [$company, $foreignWarehouse]))->assertNotFound();
        $this->post(route('stock.store', $company), ['name' => 'İkinci Depo'])->assertRedirect(route('stock.index', $company));
        $this->postJson(route('stock.store', $company), ['name' => 'İkinci Depo'])->assertUnprocessable();
        $show = route('stock.show', [$company, $warehouse]);
        $record = route('stock.record', [$company, $warehouse]);
        $data = ['product_id' => $product, 'quantity' => 2, 'operation' => (string) Str::uuid(), 'unit_cost' => '15,20'];
        $this->postJson($record, $data + ['direction' => 'out'])->assertForbidden();
        $this->post($record, $data + ['direction' => 'in'])->assertRedirect($show);
        $this->get($show)->assertOk()->assertSee('74')->assertSee('30,4');

        $destination = (int) DB::table('warehouses')->where('company_id', $company)->where('name', 'İkinci Depo')->value('id');
        $transfer = ['direction' => 'transfer', 'product_id' => $product, 'quantity' => 4, 'operation' => (string) Str::uuid()];
        $this->postJson($record, $transfer + ['destination_id' => $destination])->assertForbidden();
        DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => 'stock.transfers.create', 'effect' => 'grant']);
        foreach ([$foreignWarehouse, $warehouse] as $invalidDestination) {
            $this->postJson($record, $transfer + ['destination_id' => $invalidDestination])
                ->assertUnprocessable()->assertJsonValidationErrors('destination_id');
        }
        $transfer['destination_id'] = $destination;
        $this->postJson($record, array_replace($transfer, ['quantity' => 6]))
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('stock_transfers', 0);
        $this->assertDatabaseCount('stock_movements', 4);

        $this->post($record, $transfer)->assertRedirect($show);
        $this->post($record, $transfer)->assertRedirect($show);
        $this->postJson($record, array_replace($transfer, ['quantity' => 3]))
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('stock_transfers', 1);
        $this->assertDatabaseHas('stock_transfers', ['created_by' => $user->id, 'source_id' => $warehouse, 'destination_id' => $destination]);
        $this->assertDatabaseCount('stock_movements', 7);
        $this->get($show)->assertOk()->assertSee('Transfer çıkışı')->assertSee('51,2');
        $this->get(route('stock.show', [$company, $destination]))->assertOk()->assertSee('Transfer girişi');

        $sourceIssue = $ledger->record($company, $warehouse, $product, (string) Str::uuid(), 1);
        $this->assertSame('15.200000', $sourceIssue['cost']);
        $destinationIssue = $ledger->record($company, $destination, $product, (string) Str::uuid(), 4);
        $this->assertSame('51.200000', $destinationIssue['cost']);
        $destinationAllocations = DB::table('stock_allocations as allocation')
            ->join('stock_layers as layer', 'layer.receipt_id', '=', 'allocation.receipt_id')
            ->where('allocation.issue_id', $destinationIssue['id'])
            ->orderBy('allocation.receipt_id')->get(['allocation.quantity', 'layer.unit_cost'])
            ->map(static fn (object $line): array => [(int) $line->quantity, (float) $line->unit_cost])->all();
        $this->assertSame([[3, 12.0], [1, 15.2]], $destinationAllocations);
    }
}
