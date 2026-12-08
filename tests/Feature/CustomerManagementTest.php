<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\ImportWorkbook;
use Tests\TestCase;

class CustomerManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_customer_flow_is_validated_and_company_scoped(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        $other = DB::table('companies')->insertGetId(['name' => 'Firma B']);
        $foreign = DB::table('customers')->insertGetId(['company_id' => $other, 'type' => 'individual', 'name' => 'Yabancı kayıt']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'CRM']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        foreach (['customers.view', 'customers.create', 'customers.update'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $this->actingAs($user);
        $list = route('customers.index', $company);
        $store = route('customers.store', $company);
        $data = ['name' => 'Örnek Müşteri', 'type' => 'corporate', 'phone' => '555 123 45 67', 'group_name' => 'Toptan', 'active' => 1];

        $this->get($list)->assertOk()->assertSee('Henüz müşteri kaydı yok.')->assertDontSee('Yabancı kayıt');
        $this->get(route('customers.create', $company))->assertOk()->assertSee('Ad veya unvan');
        $this->postJson($store, ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->post($store, $data + ['company_id' => $other])->assertRedirect($list);
        $customer = DB::table('customers')->where('company_id', $company)->value('id');
        $this->get($list)->assertOk()->assertSee('Örnek Müşteri')->assertDontSee('Yabancı kayıt');
        $this->get(route('customers.edit', [$company, $customer]))->assertOk()->assertSee('Toptan');
        $this->patch(route('customers.update', [$company, $customer]), array_replace($data, ['active' => 0]))->assertRedirect($list);
        $this->assertDatabaseHas('customers', ['id' => $customer, 'company_id' => $company, 'active' => false]);
        $this->patch(route('customers.update', [$company, $foreign]), $data)->assertNotFound();
        $this->get(route('customers.index', $other))->assertNotFound();

        DB::table('profile_permissions')->where('profile_id', $profile)->where('permission', 'customers.create')->update(['effect' => 'deny']);
        $this->postJson($store, $data)->assertForbidden()->assertJsonPath('code', 'permission_explicitly_denied');
        $this->assertDatabaseCount('customers', 2);

        $history = route('customers.history', [$company, $customer]);
        $this->get($history)->assertOk()->assertSee('Eklendi')->assertSee('Pasife alındı')->assertSee('Etkin → Pasif');
        $this->get(route('customers.history', [$company, $foreign]))->assertNotFound();
        $this->delete($history)->assertMethodNotAllowed();
        $this->patch(route('customers.update', [$company, $customer]), array_replace($data, ['active' => '0']))->assertRedirect($list);
        $this->assertDatabaseCount('customer_history', 2);

        $addresses = route('customers.addresses.index', [$company, $customer]);
        $storeAddress = route('customers.addresses.store', [$company, $customer]);
        $addressData = ['label' => 'Teslimat', 'province' => 'Sakarya', 'district' => 'Adapazarı'];
        $this->get($addresses)->assertOk()->assertSee('Henüz adres kaydı yok.');
        $this->get(route('customers.addresses.create', [$company, $customer]))->assertOk()->assertSee('Teslimat notu');
        $this->postJson($storeAddress, $addressData + ['latitude' => 40])->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->post($storeAddress, $addressData + ['latitude' => 40, 'longitude' => 30])->assertRedirect($addresses);
        $this->post($storeAddress, array_replace($addressData, ['label' => 'Depo']))->assertRedirect($addresses);
        $entry = DB::table('customer_addresses')->where('customer_id', $customer)->where('label', 'Teslimat')->value('id');
        $this->get(route('customers.addresses.edit', [$company, $customer, $entry]))->assertOk()->assertSee('Adapazarı');
        $this->patch(route('customers.addresses.update', [$company, $customer, $entry]), array_replace($addressData, ['label' => 'Merkez']))->assertRedirect($addresses);
        $this->get($addresses)->assertOk()->assertSee('Merkez')->assertSee('Depo')->assertSee('https://yandex.com/maps/?pt=', false);
        $this->get(route('customers.addresses.index', [$company, $foreign]))->assertNotFound();
        $foreignEntry = DB::table('customer_addresses')->insertGetId(['customer_id' => $foreign] + $addressData);
        $this->patch(route('customers.addresses.update', [$company, $customer, $foreignEntry]), $addressData)->assertNotFound();

        $addressHistory = route('customers.history', ['company' => $company, 'customer' => $customer, 'address' => $entry]);
        $this->get($addressHistory)->assertOk()->assertSee('Teslimat → Merkez')->assertDontSee('Depo');
        $this->get(route('customers.history', ['company' => $company, 'customer' => $customer, 'address' => $foreignEntry]))->assertNotFound();
        $this->patch(route('customers.addresses.update', [$company, $customer, $entry]), array_replace($addressData, ['label' => 'Merkez', 'latitude' => '40.000000', 'longitude' => '30.000000']))->assertRedirect($addresses);
        $this->assertDatabaseCount('customer_history', 5);

        $endpoint = route('customers.data', $company);
        $parameters = ['draw' => 2, 'start' => 0, 'length' => 1, 'search' => ['value' => 'Toptan']];
        $this->getJson($endpoint.'?'.http_build_query($parameters))
            ->assertOk()->assertJsonPath('draw', 2)->assertJsonPath('recordsTotal', 1)
            ->assertJsonPath('recordsFiltered', 1)->assertJsonPath('data.0.name', 'Örnek Müşteri')
            ->assertJsonMissingPath('data.0.notes')->assertJsonPath('data.0.actions', fn (string $html) => str_contains($html, 'https://wa.me/905551234567'));
        $parameters['search']['value'] = 'Yabancı';
        $this->getJson($endpoint.'?'.http_build_query($parameters))->assertJsonPath('recordsFiltered', 0);
        foreach (range(1, 10) as $position) {
            DB::table('customers')->insert(['company_id' => $company, 'type' => 'individual', 'name' => "Deneme {$position}"]);
        }
        $parameters = ['draw' => 3, 'start' => 0, 'length' => 10];
        $this->getJson($endpoint.'?'.http_build_query($parameters))
            ->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('recordsTotal', 11);
        $this->get($list)->assertOk()->assertSee('Sonraki')->assertDontSee('Örnek Müşteri');
        $parameters['search'] = ['value' => 'Örnek Müşteri'];
        $this->getJson($endpoint.'?'.http_build_query($parameters))
            ->assertOk()->assertJsonPath('recordsFiltered', 1)->assertJsonPath('data.0.name', 'Örnek Müşteri');
        $parameters['length'] = 11;
        $this->getJson($endpoint.'?'.http_build_query($parameters))->assertUnprocessable()->assertJsonValidationErrors('length');
        $this->getJson(route('customers.data', $other))->assertNotFound();

        DB::table('profile_permissions')->where('profile_id', $profile)->where('permission', 'customers.create')->update(['effect' => 'grant']);
        $preview = route('customers.import.preview', $company);
        $page = route('customers.import.show', $company);
        $commit = route('customers.import.commit', $company);
        $header = "Tür;\"Ad veya unvan\";Telefon;\"Müşteri grubu\";Not\n";
        $upload = fn (string $rows) => UploadedFile::fake()->createWithContent('musteriler.csv', $header.$rows);
        $count = DB::table('customers')->count();
        $this->get(route('customers.import.template', $company))->assertDownload('musteri-sablonu.csv');
        $this->post($preview, ['file' => $upload("Bireysel;Deneme 1;;;\nYanlış;Yeni Kayıt;;;\n")])->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('zaten var')->assertSee('Yanlış')->assertDontSee('Aktarımı onayla');
        $this->assertDatabaseCount('customers', $count);
        $this->post($preview, ['file' => $upload("Kurumsal;Yeni Kayıt;5551234567;Bayiler;Deneme\n")])->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Aktarımı onayla')->assertSee('Kurumsal')->assertSee('Deneme');
        $token = session('customer_import_'.$company.'_'.$user->id)['token'];
        $this->post($commit, ['token' => $token])->assertRedirect($list);
        $this->postJson($commit, ['token' => $token])->assertUnprocessable();
        $this->assertDatabaseHas('customers', ['company_id' => $company, 'name' => 'Yeni Kayıt', 'group_name' => 'Bayiler']);
        $this->assertDatabaseCount('customers', $count + 1);
        $this->assertDatabaseCount('customer_history', 6);
        $this->get(route('customers.import.show', $other))->assertNotFound();

        if (class_exists(\ZipArchive::class)) {
            $workbookPath = tempnam(sys_get_temp_dir(), 'ysm-xlsx');
            try {
                $zip = new \ZipArchive;
                $zip->open($workbookPath, \ZipArchive::OVERWRITE);
                $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="Müşteriler" sheetId="1"/></sheets></workbook>');
                $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
                $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                    .'<row r="1"><c r="A1" t="inlineStr"><is><t>Tür</t></is></c><c r="B1" t="inlineStr"><is><t>Ad veya unvan</t></is></c><c r="C1" t="inlineStr"><is><t>Telefon</t></is></c><c r="D1" t="inlineStr"><is><t>Müşteri grubu</t></is></c><c r="E1" t="inlineStr"><is><t>Not</t></is></c></row>'
                    .'<row r="2"><c r="A2" t="inlineStr"><is><t>Kurumsal</t></is></c><c r="B2" t="inlineStr"><is><t>Excel Müşterisi</t></is></c><c r="D2" t="inlineStr"><is><t>Bayiler</t></is></c></row></sheetData></worksheet>');
                $zip->close();
                $this->post($preview, ['file' => UploadedFile::fake()->createWithContent('musteriler.xlsx', file_get_contents($workbookPath))])->assertRedirect($page);
                $this->get($page)->assertOk()->assertSee('Excel Müşterisi')->assertSee('Aktarımı onayla');
                $token = session('customer_import_'.$company.'_'.$user->id)['token'];
                $this->post($commit, ['token' => $token])->assertRedirect($list);
                $this->assertDatabaseHas('customers', ['company_id' => $company, 'name' => 'Excel Müşterisi', 'group_name' => 'Bayiler']);
            } finally {
                unlink($workbookPath);
            }
        }

        DB::table('profile_permissions')->where('profile_id', $profile)->where('permission', 'customers.create')->update(['effect' => 'deny']);
        $this->postJson($preview, ['file' => $upload("Kurumsal;Yetkisiz Yeni Kayıt;;;\n")])->assertForbidden();

        $updateFile = fn (int $id) => UploadedFile::fake()->createWithContent(
            'musteriler.csv', 'Sıra No;'.$header."$id;Kurumsal;Toplu Güncelleme;5551234567;Bayiler;Not\n",
        );
        $this->post($preview, ['mode' => 'update', 'file' => $updateFile($foreign)])->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Bu firmada geçerli bir Sıra No girin.')->assertDontSee('Aktarımı onayla');
        $this->post($preview, ['mode' => 'update', 'file' => $updateFile($customer)])->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Güncellenecek Sıra No')->assertSee('Aktarımı onayla');
        $token = session('customer_import_'.$company.'_'.$user->id)['token'];
        DB::table('customers')->where('id', $customer)->update(['notes' => 'Arada değişti']);
        $this->postJson($commit, ['token' => $token])->assertUnprocessable();
        $this->post($preview, ['mode' => 'update', 'file' => $updateFile($customer)])->assertRedirect($page);
        $token = session('customer_import_'.$company.'_'.$user->id)['token'];
        $this->post($commit, ['token' => $token])->assertRedirect($list);
        $this->assertDatabaseHas('customers', ['id' => $customer, 'name' => 'Toplu Güncelleme', 'active' => false]);

        if (class_exists(\ZipArchive::class)) {
            $template = $this->get(route('customers.import.template', ['company' => $company, 'mode' => 'update']))->streamedContent();
            $file = ImportWorkbook::update($template, [$customer, 'Kurumsal', 'Excel Güncel Müşteri', null, 'Bayiler', null]);
            $this->post($preview, ['mode' => 'update', 'file' => $file])->assertRedirect($page);
            $this->get($page)->assertOk()->assertSee('Aktarımı onayla');
            $token = session('customer_import_'.$company.'_'.$user->id)['token'];
            $this->post($commit, ['token' => $token])->assertRedirect($list);
            $this->assertDatabaseHas('customers', ['id' => $customer, 'name' => 'Excel Güncel Müşteri', 'notes' => null, 'active' => false]);
        }

    }
}
