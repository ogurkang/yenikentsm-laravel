<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Deposits;
use App\Support\EmptyPackageStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmptyPackageStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_stock_tracks_physical_receipt_and_transfers_independently_of_finance(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez']);
        $foreignWarehouse = DB::table('warehouses')->insertGetId(['company_id' => $other, 'name' => 'Dış depo']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $package = DB::table('deposit_packages')->insertGetId(['company_id' => $company, 'name' => 'Cam damacana']);
        $staff = $this->staff($company, ['management.view', 'empty_packages.view', 'empty_packages.vehicles.create',
            'empty_packages.openings.create', 'empty_packages.transfers.create']);
        $viewer = $this->staff($company, ['empty_packages.view']);
        $outsider = $this->staff($other, ['empty_packages.view']);
        $warehouseLocation = 'warehouse:'.$warehouse;
        $index = route('empty_packages.index', $company);
        $vehicles = route('empty_packages.vehicles.store', $company);
        $movements = route('empty_packages.movements.store', $company);
        $this->actingAs($outsider)->get($index)->assertNotFound();
        $this->actingAs($staff)->get(route('management.dashboard', $company))->assertOk()->assertSee($index);
        $this->post($vehicles, ['plate' => '54 ab 123'])->assertRedirect($index);
        $this->postJson($vehicles, ['plate' => '54AB123'])->assertUnprocessable()->assertJsonValidationErrors('plate');
        $vehicleLocation = 'vehicle:'.DB::table('vehicles')->value('id');

        $opening = ['kind' => 'opening', 'location' => $warehouseLocation, 'package_id' => $package, 'condition' => 'intact',
            'quantity' => 5, 'operation' => (string) Str::uuid(), 'reason' => 'Başlangıç sayımı'];
        $this->post($movements, $opening)->assertRedirect();
        $this->post($movements, $opening)->assertRedirect();
        $this->postJson($movements, array_replace($opening, ['operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('location');

        $deposits = app(Deposits::class);
        $return = $deposits->receive($company, $customer, $package, (string) Str::uuid(),
            $warehouse, 2, '2026-11-29', true, 'Çatlak', $staff);
        $stock = app(EmptyPackageStock::class);
        $warehouseBalance = $stock->balances($company, $warehouseLocation)->first();
        $this->assertSame(5, (int) $warehouseBalance->intact_quantity);
        $this->assertSame(2, (int) $warehouseBalance->damaged_quantity);
        $deposits->decide($company, $customer, $return, 'rejected', 'Mali iade uygun değil', null, $viewer, false);
        $this->assertSame(2, (int) $stock->balances($company, $warehouseLocation)->first()->damaged_quantity);

        $transfer = ['kind' => 'transfer', 'location' => $warehouseLocation, 'destination' => $vehicleLocation, 'package_id' => $package,
            'condition' => 'intact', 'quantity' => 4, 'operation' => (string) Str::uuid(), 'reason' => 'Sabah sevkiyatı'];
        $this->actingAs($viewer)->postJson($movements, $transfer)->assertForbidden();
        $this->actingAs($staff)->postJson($movements, array_replace($transfer, ['destination' => $warehouseLocation]))
            ->assertUnprocessable()->assertJsonValidationErrors('destination');
        $this->postJson($movements, array_replace($transfer, ['destination' => 'warehouse:'.$foreignWarehouse]))->assertNotFound();
        $this->postJson($movements, array_replace($transfer, ['condition' => 'damaged']))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->post($movements, $transfer)->assertRedirect();
        $this->post($movements, $transfer)->assertRedirect();
        $this->postJson($movements, array_replace($transfer, ['quantity' => 3]))->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->assertSame(1, (int) $stock->balances($company, $warehouseLocation)->first()->intact_quantity);
        $this->assertSame(4, (int) $stock->balances($company, $vehicleLocation)->first()->intact_quantity);

        $back = array_replace($transfer, ['location' => $vehicleLocation, 'destination' => $warehouseLocation,
            'quantity' => 1, 'operation' => (string) Str::uuid()]);
        $this->post($movements, $back)->assertRedirect();
        $this->assertSame(2, (int) $stock->balances($company, $warehouseLocation)->first()->intact_quantity);
        $this->assertSame(3, (int) $stock->balances($company, $vehicleLocation)->first()->intact_quantity);
        $this->assertDatabaseCount('empty_package_movements', 3);
        $this->assertDatabaseCount('treasury_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->actingAs($viewer)->get(route('empty_packages.index', [$company, 'location' => $warehouseLocation]))
            ->assertOk()->assertSee('Sağlam adet')->assertDontSee('Transferi kaydet');
        $this->get(route('empty_packages.index', [$company, 'location' => $warehouseLocation, 'tab' => 'history']))
            ->assertOk()->assertSee('Müşteriden teslim alma')->assertSee('29.11.2026')->assertSee('Çatlak')
            ->assertSee('Transfer çıkışı')->assertSee('54AB123')->assertSee('Sabah sevkiyatı')->assertSee('İşlem geçmişi');
        $this->get(route('empty_packages.index', [$company, 'location' => $vehicleLocation, 'tab' => 'history']))
            ->assertOk()->assertSee('Transfer girişi')->assertSee('Depo · Merkez');
    }

    public function test_balance_and_history_pages_return_at_most_ten_records(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez']);
        $viewer = $this->staff($company, ['empty_packages.view']);
        $location = 'warehouse:'.$warehouse;
        foreach (range(1, 11) as $number) {
            $package = DB::table('deposit_packages')->insertGetId(['company_id' => $company, 'name' => 'Ambalaj '.str_pad((string) $number, 2, '0', STR_PAD_LEFT)]);
            app(EmptyPackageStock::class)->record($company, null, $location, $package, 'intact', $number, (string) Str::uuid(), 'Açılış', $viewer);
        }

        $this->actingAs($viewer);
        foreach (['balances', 'history'] as $tab) {
            $entries = $this->get(route('empty_packages.index', [$company, 'location' => $location, 'tab' => $tab]))
                ->assertOk()->viewData('entries');
            $this->assertCount(10, $entries);
            $this->assertNotNull($entries->nextPageUrl());
            $nextPage = $this->get($entries->nextPageUrl())->assertOk()->viewData('entries');
            $this->assertCount(1, $nextPage);
            $this->assertSame($tab === 'balances' ? 'Ambalaj 11' : 'Ambalaj 01', $nextPage->items()[0]->package_name);
        }
    }

    private function staff(int $company, array $permissions): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Profil '.$user->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'profile_id' => $profile, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
