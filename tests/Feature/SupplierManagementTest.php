<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\ImportWorkbook;
use Tests\TestCase;

class SupplierManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_supplier_flow_checks_validation_and_company_permissions(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        $other = DB::table('companies')->insertGetId(['name' => 'Firma B']);
        $foreign = DB::table('suppliers')->insertGetId(['company_id' => $other, 'name' => 'Başka Tedarikçi']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Tedarik']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        foreach (['suppliers.view', 'suppliers.create', 'suppliers.update'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $this->actingAs($user);
        $index = route('suppliers.index', $company);
        $store = route('suppliers.store', $company);
        $data = ['name' => 'Örnek Tedarikçi', 'payment_term_days' => 30, 'active' => 1];

        $this->get($index)->assertOk()->assertSee('Henüz tedarikçi kaydı yok.')->assertDontSee('Başka Tedarikçi');
        $this->get(route('suppliers.create', $company))->assertOk()->assertSee('Vade (gün)');
        $this->postJson($store, array_replace($data, ['payment_term_days' => -1]))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_term_days');
        $this->post($store, $data + ['company_id' => $other])->assertRedirect($index);
        $supplier = DB::table('suppliers')->where('company_id', $company)->value('id');
        $this->get($index)->assertOk()->assertSee('Örnek Tedarikçi')->assertSee('30 gün');
        $this->get(route('suppliers.edit', [$company, $supplier]))->assertOk()->assertSee('Örnek Tedarikçi');
        $this->patch(route('suppliers.update', [$company, $supplier]), array_replace($data, ['active' => 0]))->assertRedirect($index);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier, 'company_id' => $company, 'active' => false]);
        $this->patch(route('suppliers.update', [$company, $foreign]), $data)->assertNotFound();
        $this->get(route('suppliers.index', $other))->assertNotFound();

        $importPage = route('suppliers.import.show', $company);
        $preview = route('suppliers.import.preview', $company);
        $commit = route('suppliers.import.commit', $company);
        $this->get(route('suppliers.import.template', $company))->assertDownload('tedarikci-sablonu.csv');
        $header = "\"Ad veya unvan\";Telefon;\"Vade (gün)\";Not\n";
        $upload = fn (string $rows) => UploadedFile::fake()->createWithContent('tedarikciler.csv', $header.$rows);
        $this->post($preview, ['file' => $upload("Örnek Tedarikçi;;30;Mükerrer\nYeni Tedarikçi;;-1;Hatalı\n")])->assertRedirect($importPage);
        $this->get($importPage)->assertOk()->assertSee('zaten var')->assertDontSee('Aktarımı onayla');
        $this->post($preview, ['file' => $upload("Yeni Tedarikçi;;15;Örnek not\n")])->assertRedirect($importPage);
        $this->get($importPage)->assertOk()->assertSee('15')->assertSee('Örnek not')->assertSee('Aktarımı onayla');
        $token = session('supplier_import_'.$company.'_'.$user->id)['token'];
        $this->post($commit, ['token' => $token])->assertRedirect($index);
        $this->assertDatabaseHas('suppliers', ['company_id' => $company, 'name' => 'Yeni Tedarikçi', 'payment_term_days' => 15]);
        $this->postJson($commit, ['token' => $token])->assertUnprocessable();
        $this->get(route('suppliers.import.show', $other))->assertNotFound();

        $updateTemplate = $this->get(route('suppliers.import.template', ['company' => $company, 'mode' => 'update']))->streamedContent();
        $updateFile = UploadedFile::fake()->createWithContent('tedarikciler.csv', $updateTemplate."$supplier;Güncel Tedarikçi;;45;\n");
        $this->post($preview, ['mode' => 'update', 'file' => $updateFile])->assertRedirect($importPage);
        $this->get($importPage)->assertOk()->assertSee('Güncellenecek Sıra No')->assertSee('Aktarımı onayla');
        $token = session('supplier_import_'.$company.'_'.$user->id)['token'];
        $this->post($commit, ['token' => $token])->assertRedirect($index);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier, 'name' => 'Güncel Tedarikçi', 'payment_term_days' => 45, 'active' => false]);

        if (class_exists(\ZipArchive::class)) {
            $template = $this->get(route('suppliers.import.template', ['company' => $company, 'mode' => 'update']))->streamedContent();
            $file = ImportWorkbook::update($template, [$supplier, 'Excel Güncel Tedarikçi', null, 60, null]);
            $this->post($preview, ['mode' => 'update', 'file' => $file])->assertRedirect($importPage);
            $this->get($importPage)->assertOk()->assertSee('Aktarımı onayla');
            $token = session('supplier_import_'.$company.'_'.$user->id)['token'];
            $this->post($commit, ['token' => $token])->assertRedirect($index);
            $this->assertDatabaseHas('suppliers', ['id' => $supplier, 'name' => 'Excel Güncel Tedarikçi', 'payment_term_days' => 60, 'active' => false]);
        }

        DB::table('profile_permissions')->where('profile_id', $profile)->where('permission', 'suppliers.create')->update(['effect' => 'deny']);
        $this->postJson($store, $data)->assertForbidden()->assertJsonPath('code', 'permission_explicitly_denied');
    }
}
