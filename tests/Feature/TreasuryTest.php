<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TreasuryTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_cash_movements_and_transfers_produce_one_auditable_statement(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Merkez']);
        $bank = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'bank', 'name' => 'Banka']);
        $foreign = DB::table('treasury_accounts')->insertGetId(['company_id' => $other, 'method' => 'bank', 'name' => 'Diğer banka']);
        $actor = $this->staff($company, ['treasury.view', 'treasury.movements.create', 'treasury.openings.create',
            'suppliers.view', 'suppliers.account.view', 'suppliers.payments.create', 'treasury.payments.link']);
        $viewer = $this->staff($company, ['treasury.view']);
        $store = route('treasury.movements.store', [$company, $cash]);
        $cashStatement = route('treasury.statement', [$company, $cash]);
        $bankStatement = route('treasury.statement', [$company, $bank]);
        $opening = ['operation' => (string) Str::uuid(), 'kind' => 'opening', 'amount' => '1000,50',
            'movement_date' => '28.11.2026', 'note' => 'İlk kasa sayımı'];
        $this->actingAs($viewer)->postJson($store, $opening)->assertForbidden();
        $this->get(route('treasury.statement', [$company, $foreign]))->assertNotFound();
        $this->actingAs($actor)->post($store, $opening)->assertRedirect($cashStatement);
        $this->post($store, $opening)->assertRedirect($cashStatement);
        $this->postJson($store, array_replace($opening, ['operation' => (string) Str::uuid()]))->assertUnprocessable();
        $this->postJson($store, array_replace($opening, ['operation' => (string) Str::uuid(), 'kind' => 'in',
            'movement_date' => '27.11.2026']))->assertUnprocessable()->assertJsonValidationErrors('movement_date');

        $transfer = ['operation' => (string) Str::uuid(), 'kind' => 'transfer', 'amount' => '250,75',
            'movement_date' => '29.11.2026', 'note' => 'Bankaya yatırıldı'];
        foreach ([$cash, $foreign] as $invalid) {
            $this->postJson($store, $transfer + ['destination_id' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('destination_id');
        }
        $this->post($store, $transfer + ['destination_id' => $bank])->assertRedirect($cashStatement);
        $this->post($store, $transfer + ['destination_id' => $bank])->assertRedirect($cashStatement);
        $this->postJson($store, array_replace($transfer, ['destination_id' => $bank, 'amount' => '251']))
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $treasury = app(Treasury::class);
        $this->assertSame('100050', (string) $treasury->balance($company, $cash)->plus($treasury->balance($company, $bank)));
        $this->get($cashStatement)->assertOk()->assertSee('-250,75')->assertSee('749,75 TL');
        $this->get($bankStatement)->assertOk()->assertSee('+250,75')->assertSee('250,75 TL');

        foreach (['in' => '25,10', 'out' => '5,20'] as $kind => $amount) {
            $this->post($store, array_replace($transfer, ['operation' => (string) Str::uuid(), 'kind' => $kind, 'amount' => $amount]))
                ->assertRedirect($cashStatement);
        }
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $this->post(route('suppliers.payments.store', [$company, $supplier]), [
            'operation' => (string) Str::uuid(), 'amount' => '10,30', 'payment_date' => '29.11.2026',
            'method' => 'cash', 'treasury_account_id' => $cash,
        ])->assertRedirect();
        $this->actingAs($viewer)->get($cashStatement)->assertOk()->assertSee('759,35 TL')->assertSee('Tedarikçi ödemesi')
            ->assertSee('İşlem geçmişi')->assertSee($actor->name)->assertDontSee('Hareketi kaydet');
        $this->assertDatabaseCount('treasury_movements', 4);
        $this->assertDatabaseCount('supplier_payment_treasury_links', 1);
    }

    public function test_closed_month_blocks_posting_until_reopened_and_approved_correction_preserves_original(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Merkez']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Tedarikçi']);
        $permissions = ['treasury.view', 'treasury.movements.create', 'treasury.openings.create', 'treasury.openings.correct',
            'treasury.openings.approve', 'treasury.periods.manage', 'treasury.payments.link', 'suppliers.view', 'suppliers.account.view', 'suppliers.payments.create'];
        $requester = $this->staff($company, $permissions);
        $reviewer = $this->staff($company, $permissions);
        $viewer = $this->staff($company, ['treasury.view']);
        $write = route('treasury.movements.store', [$company, $cash]);
        $corrections = route('treasury.corrections.index', [$company, $cash]);
        $periods = route('treasury.periods.index', $company);
        $periodWrite = route('treasury.periods.change', $company);
        $opening = ['operation' => (string) Str::uuid(), 'kind' => 'opening', 'amount' => '100',
            'movement_date' => '01.11.2026', 'note' => 'İlk kasa sayımı'];
        $this->actingAs($requester)->post($write, $opening)->assertRedirect();
        $correction = ['operation' => (string) Str::uuid(), 'target' => '125,50', 'reason' => 'Sayım tutarı düzeltildi'];
        $submit = route('treasury.corrections.store', [$company, $cash]);
        $this->post($submit, $correction)->assertRedirect($corrections);
        $this->post($submit, $correction)->assertRedirect($corrections);
        $this->assertDatabaseCount('treasury_opening_corrections', 1);
        $id = DB::table('treasury_opening_corrections')->value('id');
        $decide = route('treasury.corrections.decide', [$company, $cash, $id]);
        $this->postJson($decide, ['decision' => 'approved'])->assertForbidden();
        $treasury = app(Treasury::class);
        $this->assertSame('10000', (string) $treasury->balance($company, $cash));

        $close = ['operation' => (string) Str::uuid(), 'period' => '2026-11', 'action' => 'closed', 'reason' => 'Ay sonu'];
        $this->actingAs($viewer)->postJson($periodWrite, $close)->assertForbidden();
        $this->actingAs($reviewer)->post($periodWrite, $close)->assertRedirect($periods);
        $this->post($periodWrite, $close)->assertRedirect($periods);
        $this->get($periods)->assertOk()->assertSee('Kapatıldı')->assertSee('Ay sonu');
        $this->postJson($write, array_replace($opening, ['operation' => (string) Str::uuid(), 'kind' => 'in']))
            ->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->postJson($decide, ['decision' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->postJson(route('suppliers.payments.store', [$company, $supplier]), [
            'operation' => (string) Str::uuid(), 'amount' => '10', 'payment_date' => '29.11.2026',
            'method' => 'cash', 'treasury_account_id' => $cash,
        ])->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->postJson(route('suppliers.payments.store', [$company, $supplier]), [
            'operation' => (string) Str::uuid(), 'amount' => '10', 'payment_date' => '29.11.2026', 'method' => 'cash',
        ])->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->assertDatabaseCount('supplier_payments', 0);
        $this->assertSame('10000', (string) $treasury->balance($company, $cash));

        $this->post($periodWrite, array_replace($close, ['operation' => (string) Str::uuid(), 'action' => 'opened', 'reason' => 'Açılış düzeltmesi']))
            ->assertRedirect($periods);
        $this->post($decide, ['decision' => 'approved'])->assertRedirect($corrections);
        $this->post($decide, ['decision' => 'approved'])->assertRedirect($corrections);
        $this->assertDatabaseHas('treasury_movements', ['kind' => 'opening', 'amount_cents' => 10000]);
        $this->assertDatabaseCount('treasury_movements', 1);
        $this->assertSame('12550', (string) $treasury->balance($company, $cash));
        $this->actingAs($viewer)->get($corrections)->assertOk()->assertSee('Onaylandı')->assertSee($reviewer->name);
        $this->get(route('treasury.statement', [$company, $cash]))->assertOk()->assertSee('+25,50')->assertSee('125,50 TL');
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
