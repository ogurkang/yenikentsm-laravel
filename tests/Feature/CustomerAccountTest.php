<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\ImportWorkbook;
use Tests\TestCase;

class CustomerAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_and_collections_reconcile_customer_and_treasury(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-29 17:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Müşteri', 'type' => 'individual']);
        $credit = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Alacaklı müşteri', 'type' => 'individual']);
        $foreign = DB::table('customers')->insertGetId(['company_id' => $other, 'name' => 'Başka müşteri', 'type' => 'individual']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Kasa']);
        $bank = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'bank', 'name' => 'Banka']);
        $foreignFund = DB::table('treasury_accounts')->insertGetId(['company_id' => $other, 'method' => 'cash', 'name' => 'Başka kasa']);
        $viewer = $this->staff($company, ['customers.view', 'customers.account.view']);
        $writer = $this->staff($company, ['customers.view', 'customers.account.view', 'customers.openings.create',
            'customers.collections.create', 'treasury.view']);
        $account = route('customers.account', [$company, $customer]);
        $open = route('customers.openings.store', [$company, $customer]);
        $collect = route('customers.collections.store', [$company, $customer]);
        $opening = ['opening_operation' => (string) Str::uuid(), 'opening_amount' => '500,25', 'opening_date' => '28.11.2026',
            'opening_side' => 'debt', 'opening_reason' => 'Eski sistem devri'];
        $this->actingAs($viewer)->postJson($open, $opening)->assertForbidden();
        $this->get(route('customers.account', [$company, $foreign]))->assertNotFound();
        $this->actingAs($writer)->get($account)->assertOk()->assertSee('Açılışı kaydet');
        foreach (['2026-11-28', '31.02.2026', '28/11.2026'] as $invalid) {
            $this->postJson($open, array_replace($opening, ['opening_date' => $invalid]))
                ->assertUnprocessable()->assertJsonValidationErrors('opening_date');
        }
        $this->postJson($open, array_replace($opening, ['opening_date' => '30/11/2026']))
            ->assertUnprocessable()->assertJsonValidationErrors('opening_date');
        $this->post($open, $opening)->assertRedirect($account);
        $this->post($open, array_replace($opening, ['opening_date' => '28/11/2026']))->assertRedirect($account);
        $this->postJson($open, array_replace($opening, ['opening_operation' => (string) Str::uuid()]))->assertUnprocessable();
        $this->post(route('customers.openings.store', [$company, $credit]), array_replace($opening, ['opening_side' => 'credit',
            'opening_amount' => '12,75', 'opening_operation' => (string) Str::uuid()]))->assertRedirect();
        $treasury = app(Treasury::class);
        $this->assertSame('0', (string) $treasury->balance($company, $cash));
        $this->assertSame('0', (string) $treasury->balance($company, $bank));
        $this->get(route('customers.account', [$company, $credit]))->assertOk()->assertSee('-12,75 TL')->assertSee('Açılış alacağı');

        $payment = ['collection_operation' => (string) Str::uuid(), 'amount' => '200,10', 'collection_date' => '29.11.2026',
            'account_id' => $bank, 'reference' => 'DEKONT-01'];
        $this->actingAs($viewer)->postJson($collect, $payment)->assertForbidden();
        $this->actingAs($writer)->postJson($collect, array_replace($payment, ['account_id' => $foreignFund]))->assertUnprocessable();
        $this->postJson($collect, array_replace($payment, ['collection_date' => '27.11.2026']))->assertUnprocessable();
        $this->post($collect, $payment)->assertRedirect($account);
        $this->post($collect, $payment)->assertRedirect($account);
        $this->postJson($collect, array_replace($payment, ['amount' => '201']))->assertUnprocessable();
        $this->get($account)->assertOk()->assertSee('300,15 TL')->assertSee('İşlem geçmişi')->assertSee('DEKONT-01');
        $this->assertSame('20010', (string) $treasury->balance($company, $bank));

        $this->post($collect, array_replace($payment, ['amount' => '310,15', 'account_id' => $cash,
            'collection_operation' => (string) Str::uuid()]))->assertRedirect($account);
        $response = $this->get($account)->assertOk()->assertSee('-10,00 TL');
        $this->assertSame('1000', (string) $response->viewData('summary')['advance']);
        $this->assertSame('0', (string) $response->viewData('summary')['debt']);
        $this->get(route('treasury.statement', [$company, $cash]))->assertOk()->assertSee('Müşteri tahsilatı')->assertSee('+310,15');
        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $writer);
        $this->postJson($collect, array_replace($payment, ['collection_operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->assertDatabaseCount('customer_collections', 2);
        $this->assertDatabaseCount('customer_opening_balances', 2);
        $this->assertDatabaseCount('treasury_movements', 0);
    }

    public function test_bulk_openings_roll_back_together_and_correction_requires_approval(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-29 17:00', 'Europe/Istanbul'));
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $first = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Birinci müşteri', 'type' => 'individual']);
        $second = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'İkinci müşteri', 'type' => 'individual']);
        $permissions = ['customers.view', 'customers.account.view', 'customers.openings.create', 'customers.openings.correct', 'customers.openings.approve'];
        $writer = $this->staff($company, $permissions);
        $reviewer = $this->staff($company, $permissions);
        $viewer = $this->staff($company, ['customers.view', 'customers.account.view']);
        $import = route('customers.openings.import', $company);
        $preview = route('customers.openings.preview', $company);
        $commit = route('customers.openings.commit', $company);
        $this->actingAs($viewer)->get($import)->assertForbidden();
        $template = $this->actingAs($writer)->get(route('customers.openings.template', $company))->assertDownload('musteri-acilis-sablonu.csv')->streamedContent();
        $this->assertStringContainsString('Müşteri Sıra No', $template);
        $duplicate = $template."{$first};Borç;100;01.10.2026;Devir\n{$first};Alacak;20;01.11.2026;Tekrar\n";
        $this->post($preview, ['file' => UploadedFile::fake()->createWithContent('hata.csv', $duplicate)])->assertRedirect($import);
        $this->get($import)->assertOk()->assertSee('birden fazla kez')->assertDontSee('Aktarımı onayla');
        $rows = $template."{$first};Borç;100;01.10.2026;Devir\n{$second};Alacak;20;01.11.2026;Devir\n";
        $this->post($preview, ['file' => UploadedFile::fake()->createWithContent('acilis.csv', $rows)])->assertRedirect($import);
        $token = $this->get($import)->assertOk()->viewData('preview')['token'];
        app(Treasury::class)->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $reviewer);
        $this->postJson($commit, ['token' => $token])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('customer_opening_balances', 0);

        $this->post($preview, ['file' => ImportWorkbook::update($template, [$first, 'Borç', '100,50', '01/10/2026', 'Excel devri'])])->assertRedirect($import);
        $token = $this->get($import)->assertOk()->assertSee('Excel devri')->viewData('preview')['token'];
        $this->post($commit, ['token' => $token])->assertRedirect($import);
        $this->postJson($commit, ['token' => $token])->assertUnprocessable();
        $this->assertDatabaseHas('customer_opening_balances', ['customer_id' => $first, 'signed_cents' => 10050]);

        $list = route('customers.openings.corrections', [$company, $first]);
        $store = route('customers.openings.corrections.store', [$company, $first]);
        $form = ['operation' => (string) Str::uuid(), 'target' => '85,25', 'reason' => 'Mutabakat farkı'];
        $this->post($store, $form)->assertRedirect($list);
        $this->post($store, $form)->assertRedirect($list);
        $this->get($list)->assertOk()->assertSee('Onay bekliyor');
        $id = DB::table('customer_opening_corrections')->value('id');
        $decide = route('customers.openings.corrections.decide', [$company, $first, $id]);
        $this->postJson($decide, ['decision' => 'approved'])->assertForbidden();
        $account = route('customers.account', [$company, $first]);
        $this->get($account)->assertOk()->assertSee('100,50 TL');
        $this->actingAs($reviewer)->post($decide, ['decision' => 'approved'])->assertRedirect($list);
        $this->post($decide, ['decision' => 'approved'])->assertRedirect($list);
        $this->actingAs($viewer)->get($account)->assertOk()->assertSee('Açılış düzeltmesi')->assertSee('85,25 TL')->assertSee('-15,25');
        $this->assertDatabaseHas('customer_opening_balances', ['customer_id' => $first, 'signed_cents' => 10050]);
        $this->assertDatabaseCount('customer_opening_corrections', 1);
        $this->assertDatabaseCount('customer_collections', 0);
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
