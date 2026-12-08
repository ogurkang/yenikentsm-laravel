<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_report_reconciles_kpis_and_exports_excel_compatible_csv(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri A', 'type' => 'individual', 'active' => true]);
        $warehouse = DB::table('warehouses')->insertGetId(['company_id' => $company, 'name' => 'Merkez']);
        $order = DB::table('orders')->insertGetId(['company_id' => $company, 'customer_id' => $customer, 'operation_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'order'), 'status' => 'accepted', 'channel' => 'phone', 'price_channel' => 'retail', 'total_cents' => 11000, 'actor_id' => $user->id, 'actor_name' => $user->name, 'recorded_at' => now()]);
        DB::table('order_deliveries')->insert(['company_id' => $company, 'order_id' => $order, 'warehouse_id' => $warehouse, 'operation_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'delivery'), 'delivered_on' => '2026-12-05', 'net_cents' => 10000, 'gross_cents' => 11000, 'cost' => 50, 'actor_id' => $user->id, 'actor_name' => $user->name, 'recorded_at' => now()]);
        $account = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Kasa']);
        DB::table('customer_collections')->insert(['company_id' => $company, 'customer_id' => $customer, 'account_id' => $account, 'operation_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'collection'), 'amount_cents' => 6000, 'collection_date' => '2026-12-05', 'actor_id' => $user->id, 'actor_name' => $user->name, 'recorded_at' => now()]);
        $category = DB::table('expense_categories')->insertGetId(['company_id' => $company, 'name' => 'Yakıt']);
        DB::table('expenses')->insert(['company_id' => $company, 'category_id' => $category, 'operation_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'expense'), 'description' => 'Yakıt', 'expense_date' => '2026-12-05', 'amount_cents' => 1000, 'actor_id' => $user->id, 'actor_name' => $user->name, 'recorded_at' => now()]);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id, 'is_owner' => true, 'active' => true]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Yönetici']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => 'reports.view', 'effect' => 'grant']);

        $this->actingAs($user);
        $index = route('reports.index', $company);
        $this->get($index.'?from=2026-12-05&to=2026-12-05')->assertOk()->assertSee('110,00 TL')->assertSee('60,00 TL')->assertSee('10,00 TL')->assertSee('50,00 TL');
        $csv = $this->get(route('reports.export', [$company, 'from' => '2026-12-05', 'to' => '2026-12-05', 'format' => 'csv']))->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringContainsString('Teslimat', $csv);
        $this->get(route('reports.export', [$company, 'from' => '2026-12-05', 'to' => '2026-12-05', 'format' => 'print']))->assertOk()->assertSee('Yenikent Su Market raporu');
    }

    public function test_report_is_company_scoped_and_requires_permission(): void
    {
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id, 'is_owner' => true, 'active' => true]);
        $this->actingAs($user)->get(route('reports.index', $company))->assertForbidden();
    }
}
