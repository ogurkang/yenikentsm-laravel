<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\Expenses;
use App\Support\Orders;
use App\Support\StockLedger;
use App\Support\Treasury;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $actor = User::query()->firstOrCreate(
            ['email' => 'demo@yenikentsu.test'],
            ['name' => 'DEMO Yönetici', 'password' => 'Demo1234!'],
        );
        DB::table('users')->where('id', $actor->id)->update(['phone' => '5550000001']);

        $platformPhone = substr(preg_replace('/[^0-9]/', '', (string) config('app.platform_admin.phone')), -10);
        $platformPassword = (string) config('app.platform_admin.password');
        if (preg_match('/^5[0-9]{9}$/', $platformPhone) === 1 && $platformPassword !== '') {
            $platformAdmin = User::query()->firstOrCreate(
                ['phone' => $platformPhone],
                ['name' => config('app.platform_admin.name'), 'email' => $platformPhone.'@ysdm.local', 'password' => $platformPassword],
            );
            $platformAdmin->forceFill(['is_platform_admin' => true])->save();
        }

        $company = $this->firstOrCreate('companies', ['name' => 'DEMO - Yenikent Su Market']);
        DB::table('company_memberships')->updateOrInsert(
            ['company_id' => $company, 'user_id' => $actor->id],
            ['active' => true, 'is_owner' => true],
        );
        $profile = DB::table('permission_profiles')->where(['company_id' => $company, 'role' => 'admin'])->value('id');
        $profile ??= DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'admin', 'name' => 'DEMO Yönetici profili']);
        DB::table('company_profile_assignments')->insertOrIgnore(['company_id' => $company, 'user_id' => $actor->id, 'profile_id' => $profile]);

        $permissions = ['management.view', 'management.rename', 'customers.view', 'customers.create', 'customers.update', 'customers.addresses.index', 'customers.orders.view', 'customers.orders.create', 'customers.orders.deliver', 'customers.account.view', 'customers.collections.create', 'customers.deposits.view', 'customers.deposits.index', 'suppliers.view', 'suppliers.create', 'suppliers.update', 'suppliers.account.view', 'suppliers.payments.create', 'suppliers.openings.create', 'suppliers.advances.apply', 'products.view', 'products.create', 'products.update', 'products.prices.view', 'products.prices.update', 'products.prices.priority', 'stock.view', 'stock.receipts.create', 'stock.openings.create', 'stock.issues.create', 'stock.losses.create', 'stock.warehouses.create', 'stock.transfers.create', 'stock.counts.create', 'stock.counts.approve', 'stock.shortages.index', 'stock.shortages.approve', 'stock.thresholds.update', 'vehicles.view', 'vehicles.create', 'vehicles.update', 'delivery_runs.view', 'delivery_runs.create', 'delivery_runs.update', 'empty_packages.view', 'empty_packages.vehicles.create', 'empty_packages.openings.create', 'empty_packages.transfers.create', 'treasury.view', 'treasury.accounts.create', 'treasury.movements.create', 'treasury.payments.link', 'expenses.view', 'expenses.create', 'expenses.categories.create', 'expenses.payments.create', 'reports.view'];
        foreach ($permissions as $permission) {
            DB::table('profile_permissions')->updateOrInsert(['profile_id' => $profile, 'permission' => $permission], ['effect' => 'grant']);
        }

        $supplier = $this->firstOrCreate('suppliers', ['company_id' => $company, 'name' => 'DEMO Kaynak Su Tedarikçisi'], ['phone' => '5550000010', 'payment_term_days' => 30, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $customer = $this->firstOrCreate('customers', ['company_id' => $company, 'name' => 'DEMO Yenikent Büfe'], ['type' => 'corporate', 'phone' => '5550000020', 'group_name' => 'Bayiler', 'notes' => 'Ekran akışlarını denemek için örnek müşteri.', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $address = $this->firstOrCreate('customer_addresses', ['customer_id' => $customer, 'label' => 'DEMO İş adresi'], ['province' => 'Ankara', 'district' => 'Yenimahalle', 'neighborhood' => 'Yenikent', 'street' => 'Örnek Sokak', 'building' => '10', 'unit' => '2', 'directions' => 'Market tabelasının yanındaki giriş.', 'delivery_note' => '09:00–18:00 arası teslim.', 'created_at' => now(), 'updated_at' => now()]);
        $product = $this->firstOrCreate('products', ['company_id' => $company, 'name' => 'DEMO 19 Litre Damacana'], ['supplier_id' => $supplier, 'brand' => 'DEMO', 'category' => 'Su', 'packaging' => 'Damacana', 'volume_liters' => 19, 'units_per_pack' => 1, 'vat_rate' => 10, 'active' => true, 'store_visible' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('products')->where('id', $product)->update(['weight_kg' => 20]);
        $price = DB::table('product_prices')->where(['company_id' => $company, 'product_id' => $product, 'price_type' => 'retail', 'customer_id' => null, 'group_name' => null])->value('id');
        if ($price === null) {
            DB::table('product_prices')->insert(['company_id' => $company, 'product_id' => $product, 'actor_id' => $actor->id, 'actor_name' => $actor->name, 'price_type' => 'retail', 'amount' => 95, 'effective_at' => now('UTC'), 'customer_id' => null, 'group_name' => null]);
        }
        $warehouse = $this->firstOrCreate('warehouses', ['company_id' => $company, 'name' => 'DEMO Ana Depo']);
        $this->firstOrCreate('vehicles', ['company_id' => $company, 'plate' => '06DEMO1'], ['brand' => 'DEMO', 'model' => 'Transit', 'current_km' => 85000, 'max_volume_liters' => 4200, 'max_weight_kg' => 1200, 'active' => true]);
        $distributor = User::query()->firstOrCreate(['email' => 'demo-dagitimci@yenikentsu.test'], ['name' => 'DEMO Dağıtıcı', 'password' => 'Demo1234!']);
        DB::table('users')->where('id', $distributor->id)->update(['phone' => '5550000002']);
        DB::table('company_memberships')->updateOrInsert(['company_id' => $company, 'user_id' => $distributor->id], ['active' => true, 'is_owner' => false]);
        $distributorProfile = DB::table('permission_profiles')->where(['company_id' => $company, 'role' => 'distributor'])->value('id');
        $distributorProfile ??= DB::table('permission_profiles')->insertGetId(['company_id' => $company, 'role' => 'distributor', 'name' => 'DEMO Dağıtıcı profili']);
        DB::table('company_profile_assignments')->insertOrIgnore(['company_id' => $company, 'user_id' => $distributor->id, 'profile_id' => $distributorProfile]);
        foreach (['delivery_runs.distributor.view', 'delivery_runs.distributor.update'] as $permission) {
            DB::table('profile_permissions')->updateOrInsert(['profile_id' => $distributorProfile, 'permission' => $permission], ['effect' => 'grant']);
        }
        $vehicle = DB::table('vehicles')->where(['company_id' => $company, 'plate' => '06DEMO1'])->value('id');
        $run = DB::table('delivery_runs')->where(['company_id' => $company, 'title' => 'DEMO Sabah dağıtımı'])->value('id');
        if ($run === null) {
            $run = DB::table('delivery_runs')->insertGetId(['company_id' => $company, 'vehicle_id' => $vehicle, 'service_date' => now('Europe/Istanbul')->addDay()->toDateString(), 'title' => 'DEMO Sabah dağıtımı', 'start_time' => '09:00', 'end_time' => '13:00', 'status' => 'published', 'note' => 'DEMO sefer planı', 'actor_id' => $actor->id, 'actor_name' => $actor->name, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('delivery_run_distributors')->insertOrIgnore(['delivery_run_id' => $run, 'user_id' => $distributor->id]);
        for ($index = 1; $index <= 6; $index++) {
            $note = sprintf('DEMO Sefer Siparişi %02d', $index);
            if (! DB::table('orders')->where(['company_id' => $company, 'customer_id' => $customer, 'note' => $note])->exists()) {
                app(Orders::class)->create($company, $customer, ['operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail', 'delivery_type' => 'address', 'address_id' => $address, 'recipient_name' => 'DEMO Sipariş Yetkilisi '.$index, 'recipient_phone' => '55500000'.str_pad((string) ($index + 30), 2, '0', STR_PAD_LEFT), 'preferred_date' => now('Europe/Istanbul')->addDay()->toDateString(), 'preferred_start' => '10:00', 'preferred_end' => '12:00', 'is_priority' => $index === 1, 'note' => $note, 'lines' => [['product_id' => $product, 'quantity' => $index + 1]]], $actor);
            }
        }
        $demoOrderIds = DB::table('orders')->where('company_id', $company)->where('customer_id', $customer)->where('note', 'like', 'DEMO Sefer Siparişi %')->orderBy('id')->pluck('id');
        foreach ($demoOrderIds as $position => $orderId) {
            DB::table('orders')->where('id', $orderId)->update(['delivery_run_id' => $run, 'delivery_sequence' => $position + 1, 'delivery_status' => 'planned']);
        }
        if (! DB::table('stock_movements')->where(['company_id' => $company, 'warehouse_id' => $warehouse, 'product_id' => $product])->exists()) {
            app(StockLedger::class)->recordOpening($company, $warehouse, $product, (string) Str::uuid(), 60, '55.000000', 'DEMO başlangıç stoğu', $actor);
        }
        $account = $this->firstOrCreate('treasury_accounts', ['company_id' => $company, 'method' => 'cash', 'name' => 'DEMO Merkez Kasa']);
        if (! DB::table('treasury_movements')->where(['company_id' => $company, 'account_id' => $account, 'kind' => 'opening'])->exists()) {
            app(Treasury::class)->recordMovement($company, ['account_id' => $account, 'destination_id' => null, 'operation' => (string) Str::uuid(), 'kind' => 'opening', 'amount_cents' => 250000, 'movement_date' => now('Europe/Istanbul')->toDateString(), 'note' => 'DEMO açılış bakiyesi'], $actor);
        }
        $category = $this->firstOrCreate('expense_categories', ['company_id' => $company, 'name' => 'DEMO Genel gider']);
        if (! DB::table('expenses')->where(['company_id' => $company, 'description' => 'DEMO Örnek elektrik gideri'])->exists()) {
            app(Expenses::class)->record($company, ['category_id' => $category, 'operation' => (string) Str::uuid(), 'expense_date' => now('Europe/Istanbul')->toDateString(), 'description' => 'DEMO Örnek elektrik gideri', 'amount_cents' => 18500], $actor);
        }
        $orderExists = DB::table('orders')->where(['company_id' => $company, 'customer_id' => $customer, 'note' => 'DEMO Sipariş: teslimat öncesi değişiklik denemesi'])->exists();
        if (! $orderExists) {
            app(Orders::class)->create($company, $customer, ['operation' => (string) Str::uuid(), 'channel' => 'phone', 'price_channel' => 'retail', 'delivery_type' => 'address', 'address_id' => $address, 'recipient_name' => 'DEMO Market Yetkilisi', 'recipient_phone' => '5550000021', 'preferred_date' => now('Europe/Istanbul')->addDay()->toDateString(), 'preferred_start' => '10:00', 'preferred_end' => '12:00', 'is_priority' => true, 'note' => 'DEMO Sipariş: teslimat öncesi değişiklik denemesi', 'lines' => [['product_id' => $product, 'quantity' => 10]]], $actor);
        }

        $subscription = DB::table('subscriptions')->where(['company_id' => $company, 'customer_id' => $customer, 'name' => 'DEMO Haftalık Damacana'])->value('id');
        if ($subscription === null) {
            $subscription = DB::table('subscriptions')->insertGetId(['company_id' => $company, 'customer_id' => $customer, 'name' => 'DEMO Haftalık Damacana', 'frequency' => 'weekly', 'start_date' => now('Europe/Istanbul')->toDateString(), 'next_order_date' => now('Europe/Istanbul')->addDay()->toDateString(), 'status' => 'active', 'pricing_mode' => 'fixed', 'channel' => 'phone', 'price_channel' => 'retail', 'delivery_type' => 'address', 'address_id' => $address, 'preferred_start' => '10:00', 'preferred_end' => '12:00', 'note' => 'DEMO abonelik siparişi', 'actor_id' => $actor->id, 'actor_name' => $actor->name, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('subscription_items')->insert(['subscription_id' => $subscription, 'product_id' => $product, 'quantity' => 2, 'fixed_unit_price' => 90, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->command?->info("DEMO verileri hazır. Firma: {$company}, kullanıcı telefonu: 5550000001, parola: Demo1234!");
    }

    private function firstOrCreate(string $table, array $where, array $values = []): int
    {
        $id = DB::table($table)->where($where)->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table($table)->insertGetId($where + $values);
    }
}
