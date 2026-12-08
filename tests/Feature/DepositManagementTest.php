<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Deposits;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DepositManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_record_deposits_and_a_manager_can_review_the_original_amount(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-29 18:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $foreignCustomer = DB::table('customers')->insertGetId(['company_id' => $other, 'name' => 'Öteki müşteri', 'type' => 'individual']);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez depo']);
        $foreignWarehouse = DB::table('warehouses')->insertGetId(['company_id' => $other, 'name' => 'Öteki depo']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Merkez kasa']);

        $viewer = $this->staff($company, 'distributor', []);
        $clerk = $this->staff($company, 'accounting', ['issue', 'receive', 'approve']);
        $manager = $this->staff($company, 'admin', ['packages.create', 'approve']);
        $all = route('customers.deposits.index', [$company, $customer]);
        $returns = route('customers.deposits.index', [$company, $customer, 'tab' => 'returns']);
        $packages = route('customers.deposits.packages.store', [$company, $customer]);
        $issue = route('customers.deposits.issues.store', [$company, $customer]);
        $receive = route('customers.deposits.returns.store', [$company, $customer]);

        $this->actingAs($viewer)->get(route('customers.index', $company))->assertOk()->assertSee($all);
        $this->get($all)->assertOk()->assertDontSee('Ambalaj türü ekle')->assertDontSee('Ambalaj gönderimi kaydet');
        $this->get(route('customers.deposits.index', [$company, $foreignCustomer]))->assertNotFound();
        $this->postJson($packages, ['package_name' => 'Cam damacana'])->assertForbidden();
        $this->actingAs($manager)->get($all)->assertOk()->assertSee('Ambalaj türü ekle');
        $this->post($packages, ['package_name' => 'Cam damacana'])->assertRedirect();
        $this->postJson($packages, ['package_name' => 'Cam damacana'])->assertUnprocessable()->assertJsonValidationErrors('package_name');
        $package = DB::table('deposit_packages')->value('id');

        $form = ['package_id' => $package, 'quantity' => 1, 'operation' => (string) Str::uuid(),
            'unit_price' => '100', 'account_id' => $cash, 'date' => '27/11/2026'];
        $this->actingAs($clerk)->from($all)->postJson($issue, array_replace($form, ['date' => '2026-11-27']))
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->post($issue, $form)->assertRedirect();
        $this->post($issue, array_replace($form, ['operation' => (string) Str::uuid(), 'unit_price' => '120', 'date' => '28.11.2026']))
            ->assertRedirect();
        $this->get($all)->assertOk()->assertSee('27.11.2026')->assertSee('120,00 TL')->assertSee('İşlem geçmişi');

        $receipt = ['package_id' => $package, 'quantity' => 1, 'operation' => (string) Str::uuid(),
            'warehouse_id' => $warehouse, 'condition' => 'damaged', 'date' => '29.11.2026'];
        $this->postJson($receive, $receipt)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $receipt['reason'] = 'Çatlak';
        $this->postJson($receive, array_replace($receipt, ['warehouse_id' => $foreignWarehouse]))->assertNotFound();
        $this->post($receive, $receipt)->assertRedirect($returns);
        $id = DB::table('deposit_returns')->value('id');
        $review = route('customers.deposits.returns.review', [$company, $customer, $id]);
        $decide = route('customers.deposits.returns.decide', [$company, $customer, $id]);
        $this->get($returns)->assertOk()->assertSee('Onay bekliyor')->assertDontSee($review);
        $this->get($review)->assertForbidden();
        $this->postJson($decide, ['decision' => 'approved', 'expected_cents' => '10000', 'account_id' => $cash])->assertForbidden();
        $treasury = app(Treasury::class);
        $this->assertSame('22000', (string) $treasury->balance($company, $cash));

        $this->actingAs($manager)->get($returns)->assertOk()->assertSee($review);
        $this->get($review)->assertOk()->assertSee('100,00 TL')->assertSee('Çatlak');
        $this->from($review)->postJson($decide, ['decision' => 'approved', 'expected_cents' => '12000', 'account_id' => $cash])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertDatabaseHas('deposit_returns', ['id' => $id, 'decision' => null]);
        $this->post($decide, ['decision' => 'approved', 'expected_cents' => '10000', 'account_id' => $cash])->assertRedirect($returns);
        $this->post($decide, ['decision' => 'approved', 'expected_cents' => '10000', 'account_id' => $cash])->assertRedirect($returns);
        $this->actingAs($viewer)->get($returns)->assertOk()->assertSee('Onaylandı')->assertSee('100,00 TL')->assertSee($manager->name);
        $this->assertSame('12000', (string) $treasury->balance($company, $cash));
        $this->assertDatabaseCount('treasury_movements', 3);

        $this->actingAs($clerk)->post($receive, array_replace($receipt, ['operation' => (string) Str::uuid()]))->assertRedirect($returns);
        $ret = route('customers.deposits.returns.decide', [$company, $customer, DB::table('deposit_returns')->max('id')]);
        $this->actingAs($manager)->postJson($ret, ['decision' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('decision_reason');
        $this->post($ret, ['decision' => 'rejected', 'decision_reason' => 'Ambalaj kabul koşullarına uymuyor.'])->assertRedirect($returns);
        $this->get($returns)->assertOk()->assertSee('Reddedildi')->assertSee('Ambalaj kabul koşullarına uymuyor.');
        $this->assertDatabaseCount('treasury_movements', 3);
    }

    public function test_deposit_history_limits_each_page_to_ten_records(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $package = DB::table('deposit_packages')->insertGetId(['company_id' => $company, 'name' => 'Kasa']);
        $viewer = $this->staff($company, 'distributor', []);
        foreach (range(1, 11) as $quantity) {
            app(Deposits::class)->issue($company, $customer, $package,
                (string) Str::uuid(), $quantity, 0, '2026-11-29', null, $viewer);
        }

        $response = $this->actingAs($viewer)->get(route('customers.deposits.index', [$company, $customer]))->assertOk();
        $entries = $response->viewData('entries');
        $this->assertCount(10, $entries);
        $this->assertNotNull($entries->nextPageUrl());
        $previous = $this->get($entries->nextPageUrl())->assertOk()->viewData('entries');
        $this->assertCount(1, $previous);
        $this->assertSame(1, (int) $previous->items()[0]->quantity);
    }

    private function staff(int $company, string $role, array $actions): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => $role, 'name' => 'Profil']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        $permissions = ['customers.view', 'customers.deposits.view', ...array_map(static fn (string $action): string => 'customers.deposits.'.$action, $actions)];
        foreach ($permissions as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
