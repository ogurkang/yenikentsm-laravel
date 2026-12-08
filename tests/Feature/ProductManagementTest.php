<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ProductPricing;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\ImportWorkbook;
use Tests\TestCase;

class ProductManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_products_are_linked_only_to_a_supplier_in_the_same_company(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Firma A']);
        $other = DB::table('companies')->insertGetId(['name' => 'Firma B']);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $company, 'name' => 'Örnek Tedarikçi']);
        $foreign = DB::table('suppliers')->insertGetId(['company_id' => $other, 'name' => 'Yabancı Tedarikçi']);
        DB::table('company_memberships')->insert(['company_id' => $company, 'user_id' => $user->id]);
        $profile = DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'Ürün']);
        DB::table('company_profile_assignments')->insert(['company_id' => $company, 'user_id' => $user->id, 'profile_id' => $profile]);
        foreach (['products.view', 'products.create', 'products.update'] as $permission) {
            DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => $permission, 'effect' => 'grant']);
        }

        $data = ['name' => 'Örnek Ürün', 'supplier_id' => $supplier, 'volume_liters' => '1.500', 'units_per_pack' => 6, 'vat_rate' => '10.00', 'active' => 1, 'store_visible' => 0];
        $store = route('products.store', $company);
        $list = route('products.index', $company);
        $this->actingAs($user)->get(route('products.create', $company))
            ->assertOk()->assertSee('Örnek Tedarikçi')->assertDontSee('Yabancı Tedarikçi');
        $this->postJson($store, array_replace($data, ['supplier_id' => $foreign, 'units_per_pack' => 0]))
            ->assertUnprocessable()->assertJsonValidationErrors(['supplier_id', 'units_per_pack']);
        $this->post($store, $data)->assertRedirect($list);
        $id = DB::table('products')->where('company_id', $company)->value('id');
        $this->get($list)->assertOk()->assertSee('Örnek Ürün')->assertSee('Örnek Tedarikçi');
        $this->get(route('products.index', $other))->assertNotFound();

        DB::table('suppliers')->where('id', $supplier)->update(['active' => false]);
        $this->postJson($store, $data)->assertUnprocessable()->assertJsonValidationErrors('supplier_id');
        $this->get(route('products.edit', [$company, $id]))->assertOk()->assertSee('Örnek Tedarikçi (pasif)');
        $this->patch(route('products.update', [$company, $id]), array_replace($data, ['store_visible' => 1]))->assertRedirect($list);
        $this->assertDatabaseHas('products', ['id' => $id, 'supplier_id' => $supplier, 'store_visible' => true]);

        $pricePage = route('products.prices.index', [$company, $id]);
        $priceStore = route('products.prices.store', [$company, $id]);
        $this->get($pricePage)->assertForbidden();
        DB::table('profile_permissions')->insert([
            ['profile_id' => $profile, 'permission' => 'products.prices.view', 'effect' => 'grant'],
            ['profile_id' => $profile, 'permission' => 'products.prices.update', 'effect' => 'grant'],
        ]);
        $this->postJson($priceStore, ['price_type' => 'general', 'amount' => '15,123'])->assertUnprocessable();
        $this->post($priceStore, ['price_type' => 'general', 'amount' => '15,25'])->assertRedirect($pricePage);
        $this->post($priceStore, ['price_type' => 'general', 'amount' => '15.25'])->assertRedirect($pricePage);
        $this->post($priceStore, ['price_type' => 'general', 'amount' => '20,50'])->assertRedirect($pricePage);
        $this->post($priceStore, ['price_type' => 'retail', 'amount' => '21'])->assertRedirect($pricePage);
        $this->assertDatabaseCount('product_prices', 3);
        $this->get($pricePage)->assertOk()->assertSee('15,25 TL')->assertSee('20,50 TL')->assertSee('21,00 TL');
        $this->get(route('products.prices.index', [$other, $id]))->assertNotFound();
        $this->delete($pricePage)->assertMethodNotAllowed();

        $tiered = ['price_type' => 'wholesale', 'amount' => '100', 'bands' => "11 = 90,00\n21 = 80"];
        $this->postJson($priceStore, array_replace($tiered, ['bands' => "11 = 90\n11 = 80"]))
            ->assertUnprocessable()->assertJsonValidationErrors('bands');
        $this->post($priceStore, $tiered)->assertRedirect($pricePage);
        $this->post($priceStore, $tiered)->assertRedirect($pricePage);
        $this->post($priceStore, array_replace($tiered, ['bands' => "11 = 85\n21 = 80"]))->assertRedirect($pricePage);
        $this->assertDatabaseCount('product_prices', 5);
        $this->assertDatabaseCount('product_price_bands', 4);
        $this->get($pricePage)->assertOk()
            ->assertSee('11. adetten itibaren 90,00 TL')->assertSee('11. adetten itibaren 85,00 TL');

        $customer = DB::table('customers')->insertGetId(['company_id' => $company, 'name' => 'Örnek', 'type' => 'individual', 'group_name' => 'Bayiler']);
        $foreignCustomer = DB::table('customers')->insertGetId(['company_id' => $other, 'name' => 'Diğer', 'type' => 'individual', 'group_name' => 'Yabancı']);
        $this->postJson($priceStore, ['price_type' => 'customer', 'customer_id' => $foreignCustomer, 'amount' => '12'])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $this->postJson($priceStore, ['price_type' => 'group', 'group_name' => 'Yabancı', 'amount' => '13'])->assertUnprocessable()->assertJsonValidationErrors('group_name');
        $this->post($priceStore, ['price_type' => 'customer', 'customer_id' => $customer, 'amount' => '12'])->assertRedirect($pricePage);
        $this->post($priceStore, ['price_type' => 'group', 'group_name' => 'Bayiler', 'amount' => '13'])->assertRedirect($pricePage);
        $this->get($pricePage)->assertOk()->assertSee('Müşteri Sıra No '.$customer)->assertSee('Grup · Bayiler')->assertSee('20,50 TL');
        $this->assertDatabaseCount('product_prices', 7);

        $priorityPage = route('products.priority.show', $company);
        $priorityStore = route('products.priority.store', $company);
        $this->get($priorityPage)->assertForbidden();
        DB::table('profile_permissions')->insert(['profile_id' => $profile, 'permission' => 'products.prices.priority', 'effect' => 'grant']);
        $this->get($priorityPage)->assertOk()->assertSee('Firma fiyat önceliği');
        $this->postJson($priorityStore, ['priority' => ['group', 'group', 'channel', 'general']])->assertUnprocessable();
        $priority = ['group', 'customer', 'channel', 'general'];
        $this->post($priorityStore, ['priority' => $priority])->assertRedirect($priorityPage);
        $this->post($priorityStore, ['priority' => $priority])->assertRedirect($priorityPage);
        $this->assertDatabaseCount('company_price_priorities', 1);
        $this->assertSame($priority, json_decode(DB::table('company_price_priorities')->where('company_id', $company)->value('priority'), true));
        $this->get(route('products.priority.show', $other))->assertNotFound();

        DB::table('product_prices')->where('company_id', $company)->update(['effective_at' => '2026-11-01 00:00:00.000000']);
        DB::table('company_price_priorities')->where('company_id', $company)->update(['effective_at' => '2026-11-15 00:00:00.000000']);
        $pricing = app(ProductPricing::class);
        $before = new \DateTimeImmutable('2026-11-10T12:00:00+03:00');
        $after = new \DateTimeImmutable('2026-11-20T12:00:00+03:00');
        $this->assertSame('24.00', $pricing->quote($company, $id, $customer, 'Bayiler', 'wholesale', 2, $before)['subtotal']);
        $this->assertSame('26.00', $pricing->quote($company, $id, $customer, 'Bayiler', 'wholesale', 2, $after)['subtotal']);
        $this->assertSame('2250.00', $pricing->quote($company, $id, null, null, 'wholesale', 25, $after)['subtotal']);
        $this->assertSame('channel', $pricing->quote($company, $id, null, null, 'retail', 1, $after)['source']);
        $this->assertNull($pricing->quote($company, $id, $foreignCustomer, 'Bayiler', 'wholesale', 2, $after));

        DB::table('suppliers')->where('id', $supplier)->update(['active' => true]);
        $import = route('products.import.show', $company);
        $preview = route('products.import.preview', $company);
        $commit = route('products.import.commit', $company);
        $template = $this->get(route('products.import.template', $company))->assertDownload('urun-sablonu.csv')->streamedContent();
        $upload = fn (string $row) => UploadedFile::fake()->createWithContent('urunler.csv', $template.$row);
        $this->post($preview, ['file' => $upload("Yeni Ürün;$foreign;;;;;1,5;0,5;6;10;Örnek\n")])->assertRedirect($import);
        $this->get($import)->assertOk()->assertSee('Tedarikçi bu firmaya ait ve etkin olmalıdır.')->assertDontSee('Aktarımı onayla');
        $this->post($preview, ['file' => $upload("Yeni Ürün;$supplier;;;;;1,5;0,5;6;10;Örnek\n")])->assertRedirect($import);
        $this->get($import)->assertOk()->assertSee('Yeni Ürün')->assertSee('Aktarımı onayla');
        $token = session('product_import_'.$company.'_'.$user->id)['token'];
        DB::table('suppliers')->where('id', $supplier)->update(['active' => false]);
        $this->postJson($commit, ['token' => $token])->assertUnprocessable();
        DB::table('suppliers')->where('id', $supplier)->update(['active' => true]);
        $this->post($commit, ['token' => $token])->assertRedirect($list);
        $this->assertDatabaseHas('products', ['company_id' => $company, 'name' => 'Yeni Ürün', 'supplier_id' => $supplier, 'units_per_pack' => 6, 'store_visible' => false]);

        $updateTemplate = $this->get(route('products.import.template', ['company' => $company, 'mode' => 'update']))->streamedContent();
        $updateFile = UploadedFile::fake()->createWithContent('urunler.csv', $updateTemplate."$id;Güncel Ürün;$supplier;;;;;2,5;0,5;12;10;\n");
        $this->post($preview, ['mode' => 'update', 'file' => $updateFile])->assertRedirect($import);
        $this->get($import)->assertOk()->assertSee('Güncellenecek Sıra No')->assertSee('Aktarımı onayla');
        $token = session('product_import_'.$company.'_'.$user->id)['token'];
        $this->post($commit, ['token' => $token])->assertRedirect($list);
        $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Güncel Ürün', 'units_per_pack' => 12, 'store_visible' => true]);

        if (class_exists(\ZipArchive::class)) {
            $template = $this->get(route('products.import.template', ['company' => $company, 'mode' => 'update']))->streamedContent();
            $file = ImportWorkbook::update($template, [$id, 'Excel Güncel Ürün', $supplier, null, null, null, null, '2,5', '0,5', 18, 10, null]);
            $this->post($preview, ['mode' => 'update', 'file' => $file])->assertRedirect($import);
            $this->get($import)->assertOk()->assertSee('Aktarımı onayla');
            $token = session('product_import_'.$company.'_'.$user->id)['token'];
            $this->post($commit, ['token' => $token])->assertRedirect($list);
            $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Excel Güncel Ürün', 'units_per_pack' => 18, 'store_visible' => true]);
        }
        $this->assertDatabaseCount('product_prices', 7);

        $this->expectException(QueryException::class);
        DB::table('products')->where('id', $id)->update(['supplier_id' => $foreign]);
    }
}
