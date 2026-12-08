<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TreasuryCashCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_discrepancy_requires_fresh_reconciliation_before_month_close(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-29 18:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Merkez']);
        $bank = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'bank', 'name' => 'Banka']);
        $requester = $this->staff($company);
        $reviewer = $this->staff($company);
        $treasury = app(Treasury::class);
        $date = '29.11.2026';
        $movement = ['account_id' => $cash, 'destination_id' => null, 'operation' => (string) Str::uuid(),
            'kind' => 'opening', 'amount_cents' => 10000, 'movement_date' => '2026-11-29', 'note' => 'Açılış'];
        $treasury->recordMovement($company, $movement, $requester);

        $index = route('treasury.cash_counts.index', [$company, $cash]);
        $store = route('treasury.cash_counts.store', [$company, $cash]);
        $decide = fn (int $id): string => route('treasury.cash_counts.decide', [$company, $cash, $id]);
        $periods = route('treasury.periods.change', $company);
        $close = ['operation' => (string) Str::uuid(), 'period' => '2026-11', 'action' => 'closed', 'reason' => 'Ay sonu'];
        $count = ['operation' => (string) Str::uuid(), 'count_date' => $date, 'counted' => '85', 'reason' => 'Fiziksel kasada 15 TL eksik'];

        $this->actingAs($requester)->get(route('treasury.cash_counts.index', [$company, $bank]))->assertNotFound();
        $this->postJson($store, array_replace($count, ['reason' => null]))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->post($store, $count)->assertRedirect($index);
        $this->post($store, $count)->assertRedirect($index);
        $this->assertDatabaseCount('treasury_cash_counts', 1);
        $id = DB::table('treasury_cash_counts')->value('id');
        $this->get($index)->assertOk()->assertSee('Onay bekliyor')->assertSee('Fiziksel kasada 15 TL eksik');
        $this->assertSame('10000', (string) $treasury->balance($company, $cash));
        $this->postJson($decide($id), ['decision' => 'approved'])->assertForbidden();

        $this->actingAs($reviewer)->postJson($periods, $close)->assertUnprocessable()->assertJsonValidationErrors('period');
        foreach (['in', 'out'] as $kind) {
            $treasury->recordMovement($company, array_replace($movement, ['kind' => $kind, 'amount_cents' => 100, 'operation' => (string) Str::uuid()]), $reviewer);
        }
        $this->postJson($decide($id), ['decision' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->post($decide($id), ['decision' => 'rejected', 'decision_reason' => 'Sayım sonrası aynı güne hareket işlendi'])->assertRedirect($index);
        $this->postJson($periods, $close)->assertUnprocessable()->assertJsonValidationErrors('period');

        $this->actingAs($requester)->post($store, array_replace($count, ['operation' => (string) Str::uuid()]))->assertRedirect($index);
        $recount = DB::table('treasury_cash_counts')->max('id');
        $this->actingAs($reviewer)->post($decide($recount), ['decision' => 'approved'])->assertRedirect($index);
        $this->post($decide($recount), ['decision' => 'approved'])->assertRedirect($index);
        $this->assertSame('8500', (string) $treasury->balance($company, $cash));
        $this->get(route('treasury.statement', [$company, $cash]))->assertOk()->assertSee('-15,00')->assertSee('Kasa sayım farkı');
        $this->get($index)->assertOk()->assertSee('Onaylandı')->assertSee($reviewer->name);
        $this->post($periods, $close)->assertRedirect();
        $this->postJson($store, array_replace($count, ['operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->assertDatabaseCount('treasury_cash_counts', 2);
        $this->assertDatabaseCount('treasury_movements', 3);
    }

    private function staff(int $company): User
    {
        $user = User::factory()->create();
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Profil '.$user->id]);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        foreach (['treasury.view', 'treasury.cash_counts.create', 'treasury.cash_counts.approve', 'treasury.periods.manage'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        return $user;
    }
}
