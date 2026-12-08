<?php

namespace Tests\Feature;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use App\Support\Deposits;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DepositTest extends TestCase
{
    use RefreshDatabase;

    public function test_deposit_uses_original_fifo_amount_and_separates_receipt_from_refund(): void
    {
        $this->travelTo(now('Europe/Istanbul')->setDate(2026, 11, 29)->setTime(15, 0));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Depo']);
        $package = DB::table('deposit_packages')->insertGetId(['company_id' => $company, 'name' => 'Cam damacana']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Kasa']);
        $clerk = User::factory()->create();
        $manager = User::factory()->create();
        $deposits = app(Deposits::class);
        $treasury = app(Treasury::class);

        $operation = (string) Str::uuid();
        $first = $deposits->issue($company, $customer, $package, $operation, 2, 10000, '2026-11-27', $cash, $clerk);
        $this->assertSame($first, $deposits->issue($company, $customer, $package, $operation, 2, 10000, '2026-11-27', $cash, $clerk));
        $second = $deposits->issue($company, $customer, $package, (string) Str::uuid(), 2, 12000, '2026-11-28', $cash, $clerk);
        $loan = $deposits->issue($company, $customer, $package, (string) Str::uuid(), 1, 0, '2026-11-29', null, $clerk);
        $this->assertSame('44000', (string) $treasury->balance($company, $cash));

        $operation = (string) Str::uuid();
        $returned = $deposits->receive($company, $customer, $package, $operation, $warehouse, 1, '2026-11-29', true, 'Camda çatlak', $clerk);
        $this->assertSame($returned, $deposits->receive($company, $customer, $package, $operation, $warehouse, 1, '2026-11-29', true, 'Camda çatlak', $clerk));
        $this->assertDatabaseHas('deposit_returns', ['id' => $returned, 'warehouse_id' => $warehouse, 'decision' => null]);
        $this->assertDatabaseCount('deposit_return_allocations', 0);
        $this->assertSame(5, $deposits->outstanding($company, $customer, $package)['quantity']);
        $this->assertSame('44000', (string) $treasury->balance($company, $cash));

        try {
            $deposits->decide($company, $customer, $returned, 'approved', null, $cash, $clerk, false);
            $this->fail('Aynı çalışan kendi iadesini onayladı.');
        } catch (PermissionDenied) {
            $this->assertDatabaseHas('deposit_returns', ['id' => $returned, 'decision' => null]);
        }

        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $manager);
        try {
            $deposits->decide($company, $customer, $returned, 'approved', null, $cash, $manager, false);
            $this->fail('Kapalı dönemde mali iade yapıldı.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('movement_date', $exception->errors());
            $this->assertDatabaseCount('deposit_return_allocations', 0);
        }
        $treasury->changePeriod($company, '2026-11', 'opened', (string) Str::uuid(), 'İade işlemi', $manager);

        $deposits->decide($company, $customer, $returned, 'approved', null, $cash, $manager, false);
        $deposits->decide($company, $customer, $returned, 'approved', null, $cash, $manager, false);
        $this->assertDatabaseHas('deposit_return_allocations', ['deposit_return_id' => $returned, 'deposit_issue_id' => $first, 'quantity' => 1]);
        $this->assertSame('34000', (string) $treasury->balance($company, $cash));
        $balance = $deposits->outstanding($company, $customer, $package);
        $this->assertSame(4, $balance['quantity']);
        $this->assertSame('34000', (string) $balance['cents']);

        $next = $deposits->receive($company, $customer, $package, (string) Str::uuid(), $warehouse, 3, '2026-11-29', false, null, $clerk);
        $deposits->decide($company, $customer, $next, 'approved', null, $cash, $manager, false);
        $this->assertDatabaseHas('deposit_return_allocations', ['deposit_return_id' => $next, 'deposit_issue_id' => $second, 'quantity' => 2]);
        $last = $deposits->receive($company, $customer, $package, (string) Str::uuid(), $warehouse, 1, '2026-11-29', false, null, $clerk);
        $deposits->decide($company, $customer, $last, 'approved', null, null, $manager, false);
        $this->assertDatabaseHas('deposit_return_allocations', ['deposit_return_id' => $last, 'deposit_issue_id' => $loan, 'quantity' => 1]);
        $this->assertSame('0', (string) $treasury->balance($company, $cash));
        $this->assertSame(0, $deposits->outstanding($company, $customer, $package)['quantity']);
        $this->assertDatabaseCount('treasury_movements', 4);
    }
}
