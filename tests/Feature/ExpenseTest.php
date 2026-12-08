<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    public function test_expense_payments_affect_only_the_selected_account_and_cannot_exceed_the_debt(): void
    {
        $this->withoutVite();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $cash = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'cash', 'name' => 'Merkez']);
        $bank = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'bank', 'name' => 'Banka']);
        $foreign = DB::table('treasury_accounts')->insertGetId(['company_id' => $other, 'method' => 'bank', 'name' => 'Başka hesap']);
        $otherCategory = DB::table('expense_categories')->insertGetId(['company_id' => $other, 'name' => 'Başka tür']);
        $writer = $this->staff($company, ['expenses.view', 'expenses.categories.create', 'expenses.create', 'expenses.payments.create', 'treasury.view']);
        $viewer = $this->staff($company, ['expenses.view']);
        $index = route('expenses.index', $company);
        $type = route('expenses.categories.store', $company);
        $store = route('expenses.store', $company);
        $this->actingAs($viewer)->postJson($type, ['name' => 'Kira'])->assertForbidden();
        $this->actingAs($writer)->post($type, ['name' => 'Kira'])->assertRedirect($index);
        $this->postJson($type, ['name' => 'Kira'])->assertUnprocessable();
        $category = DB::table('expense_categories')->where('company_id', $company)->value('id');
        $this->get($index)->assertOk()->assertSee('Gideri kaydet');
        $form = ['category_id' => $category, 'amount' => '100,25', 'expense_date' => '28.11.2026',
            'description' => 'Depo kirası', 'operation' => (string) Str::uuid()];
        $this->postJson($store, array_replace($form, ['category_id' => $otherCategory]))->assertUnprocessable();
        $this->post($store, $form)->assertRedirect();
        $id = DB::table('expenses')->value('id');
        $show = route('expenses.show', [$company, $id]);
        $pay = route('expenses.payments.store', [$company, $id]);
        $this->post($store, $form)->assertRedirect($show);
        $this->assertDatabaseCount('expenses', 1);
        $treasury = app(Treasury::class);
        $this->assertSame('0', (string) $treasury->balance($company, $cash));
        $this->assertSame('0', (string) $treasury->balance($company, $bank));
        $payment = ['account_id' => $bank, 'amount' => '37,50', 'payment_date' => '29.11.2026',
            'operation' => (string) Str::uuid(), 'reference' => 'KIRA-001'];
        $this->actingAs($viewer)->postJson($pay, $payment)->assertForbidden();
        $this->actingAs($writer)->postJson($pay, array_replace($payment, ['account_id' => $foreign]))->assertUnprocessable();
        $this->postJson($pay, array_replace($payment, ['payment_date' => '27.11.2026']))->assertUnprocessable();
        $this->post($pay, $payment)->assertRedirect($show);
        $this->post($pay, $payment)->assertRedirect($show);
        $this->get($show)->assertOk()->assertSee('62,75 TL')->assertSee('KIRA-001');
        $this->assertSame('-3750', (string) $treasury->balance($company, $bank));
        $this->assertSame('0', (string) $treasury->balance($company, $cash));
        $this->postJson($pay, array_replace($payment, ['amount' => '63', 'operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $treasury->changePeriod($company, '2026-11', 'closed', (string) Str::uuid(), 'Ay sonu', $writer);
        $this->postJson($pay, array_replace($payment, ['amount' => '62,75', 'operation' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('movement_date');
        $this->post($pay, array_replace($payment, ['account_id' => $cash, 'payment_date' => '01.12.2026',
            'amount' => '62,75', 'operation' => (string) Str::uuid()]))->assertRedirect($show);
        $this->assertSame('-6275', (string) $treasury->balance($company, $cash));
        $this->assertSame('-3750', (string) $treasury->balance($company, $bank));
        $this->get(route('treasury.statement', [$company, $bank]))->assertOk()->assertSee('Gider ödemesi')->assertSee('-37,50');
        $this->actingAs($viewer)->get($show)->assertOk()->assertSee('0,00 TL')->assertSee('İşlem geçmişi')->assertDontSee('Ödemeyi kaydet');
        $this->assertDatabaseCount('expense_payments', 2);
    }

    public function test_expense_documents_are_private_and_follow_the_record_across_retries(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $company = DB::table('companies')->insertGetId(['name' => 'Firma']);
        $other = DB::table('companies')->insertGetId(['name' => 'Başka firma']);
        $category = DB::table('expense_categories')->insertGetId(['company_id' => $company, 'name' => 'Kira']);
        $account = DB::table('treasury_accounts')->insertGetId(['company_id' => $company, 'method' => 'bank', 'name' => 'Banka']);
        $writer = $this->staff($company, ['expenses.view', 'expenses.create', 'expenses.payments.create']);
        $viewer = $this->staff($company, ['expenses.view']);
        $outsider = $this->staff($other, ['expenses.view']);
        $noPermission = $this->staff($company, ['management.view']);
        $store = route('expenses.store', $company);
        $form = ['category_id' => $category, 'amount' => '100', 'expense_date' => '29.11.2026',
            'description' => 'Depo kirası', 'operation' => (string) Str::uuid()];
        $bytes = "%PDF-1.4\n%%EOF\n";
        $fixture = UploadedFile::fake()->createWithContent('kira.pdf', $bytes);
        $file = fn (): UploadedFile => new UploadedFile($fixture->getPathname(), 'kira.pdf', 'application/pdf', null, true);
        $text = UploadedFile::fake()->createWithContent('yukleme.txt', 'Düz metin');
        $mislabelled = new UploadedFile($text->getPathname(), 'yukleme.pdf', 'application/pdf', null, true);
        $this->actingAs($writer)->postJson($store, $form + ['document' => $mislabelled])
            ->assertUnprocessable()->assertJsonValidationErrors('document');
        $this->postJson($store, $form + ['document' => $fixture->size(5121)])
            ->assertUnprocessable()->assertJsonValidationErrors('document');
        $this->assertDatabaseCount('expenses', 0);
        $this->post($store, $form + ['document' => $file()])->assertRedirect();
        $expense = DB::table('expenses')->value('id');
        $show = route('expenses.show', [$company, $expense]);
        $this->post($store, $form + ['document' => $file()])->assertRedirect($show);
        $this->postJson($store, $form + ['document' => UploadedFile::fake()->createWithContent('kira.pdf', "%PDF-1.4\n% different\n%%EOF\n")])
            ->assertUnprocessable()->assertJsonValidationErrors('operation');

        $pay = route('expenses.payments.store', [$company, $expense]);
        $payment = ['account_id' => $account, 'payment_date' => '29.11.2026', 'amount' => '10', 'operation' => (string) Str::uuid()];
        $this->postJson($pay, array_replace($payment, ['amount' => '105', 'document' => $file()]))->assertUnprocessable();
        $this->post($pay, $payment + ['document' => $file()])->assertRedirect($show);
        $this->post($pay, $payment + ['document' => $file()])->assertRedirect($show);
        $this->assertDatabaseCount('expense_documents', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles('expense-documents'));
        $this->assertDatabaseCount('expense_payments', 1);
        $paymentId = DB::table('expense_payments')->value('id');
        $document = route('expenses.document', [$company, $expense]);
        $paymentDocument = route('expenses.payments.document', [$company, $expense, $paymentId]);
        $this->actingAs($noPermission)->get($document)->assertForbidden();
        $this->actingAs($outsider)->get($paymentDocument)->assertNotFound();
        $this->actingAs($viewer)->get(route('expenses.payments.document', [$company, $expense + 1, $paymentId]))->assertNotFound();
        foreach ([$document, $paymentDocument] as $url) {
            $this->get($url)->assertOk()->assertDownload('kira.pdf')->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent($bytes);
        }
        $this->get($show)->assertOk()->assertSee('Gider belgesini indir')->assertSee('Ödeme belgesini indir');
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
