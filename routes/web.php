<?php

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Management\AccountOpeningController;
use App\Http\Controllers\Management\CompanyHistoryController;
use App\Http\Controllers\Management\CsvImportController;
use App\Http\Controllers\Management\CustomerAccountController;
use App\Http\Controllers\Management\CustomerAddressController;
use App\Http\Controllers\Management\CustomerController;
use App\Http\Controllers\Management\DeliveryRunController;
use App\Http\Controllers\Management\DepositController;
use App\Http\Controllers\Management\EmptyPackageStockController;
use App\Http\Controllers\Management\ExpenseController;
use App\Http\Controllers\Management\OrderController;
use App\Http\Controllers\Management\OrderProductPosRefundController;
use App\Http\Controllers\Management\OrderProductReturnController;
use App\Http\Controllers\Management\PosController;
use App\Http\Controllers\Management\PosRefundController;
use App\Http\Controllers\Management\PricePriorityController;
use App\Http\Controllers\Management\ProductController;
use App\Http\Controllers\Management\ProductPriceController;
use App\Http\Controllers\Management\ReportController;
use App\Http\Controllers\Management\StockCountController;
use App\Http\Controllers\Management\StockPurchaseController;
use App\Http\Controllers\Management\StockShortageController;
use App\Http\Controllers\Management\StockSupplierReturnController;
use App\Http\Controllers\Management\StockThresholdController;
use App\Http\Controllers\Management\SubscriptionController;
use App\Http\Controllers\Management\SupplierController;
use App\Http\Controllers\Management\TreasuryCashCountController;
use App\Http\Controllers\Management\TreasuryController;
use App\Http\Controllers\Management\VehicleController;
use App\Http\Controllers\Management\WarehouseController;
use App\Http\Controllers\PlatformAdminController;
use App\Support\StockThresholds;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('companies.index');
    }

    return view('landing');
})->name('landing');

Route::middleware('guest')->group(function (): void {
    Route::view('/giris', 'auth.login')->name('login');
    Route::post('/giris', [SessionController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/cikis', [SessionController::class, 'destroy'])->name('logout');

    Route::get('/firmalar', function (Request $request) {
        if ($request->user()->isPlatformAdmin()) {
            return app(PlatformAdminController::class)->index($request);
        }

        $companies = DB::table('company_memberships')
            ->join('companies', 'companies.id', '=', 'company_memberships.company_id')
            ->where('user_id', $request->user()->getKey())
            ->where('active', true)
            ->orderBy('companies.name')
            ->orderBy('companies.id')
            ->paginate(25, ['companies.id', 'companies.name']);

        return view('management.companies', ['companies' => $companies, 'isPlatformAdmin' => false]);
    })->name('companies.index');
    Route::post('/firmalar', [PlatformAdminController::class, 'storeCompany'])->name('companies.store');
    Route::get('/firmalar/{company}/duzenle', [PlatformAdminController::class, 'editCompany'])->whereNumber('company')->name('companies.edit');
    Route::put('/firmalar/{company}', [PlatformAdminController::class, 'updateCompany'])->whereNumber('company')->name('companies.update');
    Route::get('/hesabim', [PlatformAdminController::class, 'account'])->name('platform.account');
    Route::put('/hesabim', [PlatformAdminController::class, 'updateAccount'])->name('platform.account.update');

    Route::get('/firmalar/{company}/yonetim', function (Request $request, int $company, CompanyAuthorization $authorization, StockThresholds $thresholds) {
        $authorization->authorize($request->user(), $company, 'management.view');
        $name = DB::table('companies')->where('id', $company)->value('name');

        $criticalStockCount = $authorization->allows($request->user(), $company, 'stock.view') ? $thresholds->alertCount($company) : 0;

        $canViewTreasury = $authorization->allows($request->user(), $company, 'treasury.view');

        $canViewEmptyPackages = $authorization->allows($request->user(), $company, 'empty_packages.view');
        $canViewExpenses = $authorization->allows($request->user(), $company, 'expenses.view');
        $canViewReports = $authorization->allows($request->user(), $company, 'reports.view');
        $today = now('Europe/Istanbul');
        $from = $today->copy()->startOfMonth()->toDateString();
        $to = $today->toDateString();
        $dashboardSalesCents = (int) DB::table('order_deliveries')->where('company_id', $company)->whereBetween('delivered_on', [$from, $to])->sum('gross_cents');
        $dashboardCollectionsCents = (int) DB::table('customer_collections')->where('company_id', $company)->whereBetween('collection_date', [$from, $to])->sum('amount_cents');
        $dashboardExpensesCents = (int) DB::table('expenses')->where('company_id', $company)->whereBetween('expense_date', [$from, $to])->sum('amount_cents');

        return view('management.dashboard', ['companyName' => $name, 'company' => $company, 'criticalStockCount' => $criticalStockCount,
            'canViewTreasury' => $canViewTreasury, 'canViewExpenses' => $canViewExpenses, 'canViewEmptyPackages' => $canViewEmptyPackages,
            'canViewReports' => $canViewReports, 'dashboardSalesCents' => $dashboardSalesCents, 'dashboardCollectionsCents' => $dashboardCollectionsCents,
            'dashboardExpensesCents' => $dashboardExpensesCents, 'dashboardPeriodFrom' => $from, 'dashboardPeriodTo' => $to]);
    })->whereNumber('company')->name('management.dashboard');
    Route::prefix('/firmalar/{company}/raporlar')->whereNumber('company')->name('reports.')->group(function (): void {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('/aktar', [ReportController::class, 'export'])->name('export');
    });

    Route::prefix('/firmalar/{company}/bos-ambalaj')->whereNumber('company')->name('empty_packages.')->group(function (): void {
        Route::get('/', [EmptyPackageStockController::class, 'index'])->name('index');
        Route::post('/araclar', [EmptyPackageStockController::class, 'vehicle'])->name('vehicles.store');
        Route::post('/hareketler', [EmptyPackageStockController::class, 'movement'])->name('movements.store');
    });

    Route::prefix('/firmalar/{company}/musteriler')->whereNumber(['company', 'customer'])->name('customers.')->group(function (): void {
        Route::get('/', [CustomerController::class, 'index'])->name('index');
        Route::get('/bekleyen-urunler', [OrderController::class, 'pendingDemand'])->name('orders.pending');
        Route::get('/bekleyen-urunler/{product}', [OrderController::class, 'pendingOrders'])->whereNumber('product')->name('orders.pending.product');
        Route::get('/veri', [CustomerController::class, 'data'])->name('data');
        Route::get('/aktarim', [CsvImportController::class, 'show'])->name('import.show');
        Route::get('/aktarim/sablon', [CsvImportController::class, 'template'])->name('import.template');
        Route::post('/aktarim/onizleme', [CsvImportController::class, 'preview'])->name('import.preview');
        Route::post('/aktarim/kaydet', [CsvImportController::class, 'commit'])->name('import.commit');
        Route::get('/yeni', [CustomerController::class, 'create'])->name('create');
        Route::post('/', [CustomerController::class, 'store'])->name('store');
        Route::get('/{customer}/duzenle', [CustomerController::class, 'edit'])->name('edit');
        Route::get('/{customer}/gecmis', [CustomerController::class, 'history'])->name('history');
        Route::prefix('/{customer}/abonelikler')->whereNumber('subscription')->name('subscriptions.')->group(function (): void {
            Route::get('/', [SubscriptionController::class, 'index'])->name('index');
            Route::get('/yeni', [SubscriptionController::class, 'form'])->name('create');
            Route::post('/', [SubscriptionController::class, 'save'])->name('store');
            Route::get('/{subscription}/duzenle', [SubscriptionController::class, 'form'])->name('edit');
            Route::patch('/{subscription}', [SubscriptionController::class, 'save'])->name('update');
            Route::post('/{subscription}/sonlandir', [SubscriptionController::class, 'cancel'])->name('cancel');
        });
        Route::prefix('/{customer}/siparisler')->whereNumber('order')->name('orders.')->group(function (): void {
            Route::get('/', [OrderController::class, 'index'])->name('index');
            Route::post('/', [OrderController::class, 'store'])->name('store');
            Route::get('/{order}', [OrderController::class, 'show'])->name('show');
            Route::patch('/{order}/alici', [OrderController::class, 'updateRecipient'])->name('recipient.update');
            Route::patch('/{order}/teslimat-zamani', [OrderController::class, 'updateSchedule'])->name('schedule.update');
            Route::patch('/{order}/teslimat-adresi', [OrderController::class, 'updateAddress'])->name('address.update');
            Route::patch('/{order}/kalemler/{line}/adet', [OrderController::class, 'updateQuantity'])->whereNumber('line')->name('quantity.update');
            Route::post('/{order}/kalemler/{line}/iptal', [OrderController::class, 'cancelQuantity'])->whereNumber('line')->name('quantity.cancel');
            Route::post('/{order}/kalemler', [OrderController::class, 'addLine'])->name('lines.store');
            Route::post('/{order}/teslimatlar', [OrderController::class, 'deliver'])->name('deliveries.store');
            Route::get('/{order}/urun-iadeleri', [OrderProductReturnController::class, 'index'])->name('returns.index');
            Route::post('/{order}/urun-iadeleri', [OrderProductReturnController::class, 'store'])->name('returns.store');
            Route::post('/{order}/urun-iadeleri/{returnId}/karar', [OrderProductReturnController::class, 'decide'])->whereNumber('returnId')->name('returns.decide');
            Route::post('/{order}/urun-iadeleri/{returnId}/cari-mahsup', [OrderProductReturnController::class, 'credit'])->whereNumber('returnId')->name('returns.credit');
            Route::get('/{order}/urun-iadeleri/{returnId}/siparis-mahsubu', [OrderProductReturnController::class, 'offsetOptions'])->whereNumber('returnId')->name('returns.offset.options');
            Route::post('/{order}/urun-iadeleri/{returnId}/siparis-mahsubu', [OrderProductReturnController::class, 'offset'])->whereNumber('returnId')->name('returns.offset.store');
            Route::prefix('/{order}/urun-iadeleri/{returnId}/pos')->whereNumber(['returnId', 'posRefund'])->name('returns.pos.')->group(function (): void {
                Route::get('/', [OrderProductPosRefundController::class, 'index'])->name('index');
                Route::post('/', [OrderProductPosRefundController::class, 'approve'])->name('approve');
                Route::post('/{posRefund}/teyit', [OrderProductPosRefundController::class, 'confirm'])->name('confirm');
                Route::post('/{posRefund}/iptal', [OrderProductPosRefundController::class, 'cancel'])->name('cancel');
            });
        });
        Route::prefix('/{customer}/depozito')->whereNumber('returnId')->name('deposits.')->group(function (): void {
            Route::get('/', [DepositController::class, 'index'])->name('index');
            Route::post('/ambalajlar', [DepositController::class, 'storePackage'])->name('packages.store');
            Route::post('/gonderimler', [DepositController::class, 'issue'])->name('issues.store');
            Route::post('/teslim-almalar', [DepositController::class, 'receive'])->name('returns.store');
            Route::get('/teslim-almalar/{returnId}/karar', [DepositController::class, 'review'])->name('returns.review');
            Route::post('/teslim-almalar/{returnId}/karar', [DepositController::class, 'decide'])->name('returns.decide');
        });
        Route::get('/{customer}/cari', [CustomerAccountController::class, 'show'])->name('account');
        Route::post('/{customer}/cari/acilis', [CustomerAccountController::class, 'opening'])->name('openings.store');
        Route::post('/{customer}/cari/tahsilatlar', [CustomerAccountController::class, 'collect'])->name('collections.store');
        Route::post('/{customer}/cari/pos-tahsilatlari', [CustomerAccountController::class, 'collectPos'])->name('pos.store');
        Route::post('/{customer}/cari/avans-mahsuplari', [CustomerAccountController::class, 'applyAdvance'])->name('advances.apply');
        Route::get('/acilis-aktarimi', [AccountOpeningController::class, 'import'])->defaults('module', 'customers')->name('openings.import');
        Route::get('/acilis-aktarimi/sablon', [AccountOpeningController::class, 'template'])->defaults('module', 'customers')->name('openings.template');
        Route::post('/acilis-aktarimi/onizleme', [AccountOpeningController::class, 'preview'])->defaults('module', 'customers')->name('openings.preview');
        Route::post('/acilis-aktarimi/kaydet', [AccountOpeningController::class, 'commit'])->defaults('module', 'customers')->name('openings.commit');
        Route::get('/{customer}/cari/acilis-duzeltmeleri', [AccountOpeningController::class, 'corrections'])->defaults('module', 'customers')->name('openings.corrections');
        Route::post('/{customer}/cari/acilis-duzeltmeleri', [AccountOpeningController::class, 'requestCorrection'])->defaults('module', 'customers')->name('openings.corrections.store');
        Route::post('/{customer}/cari/acilis-duzeltmeleri/{correction}', [AccountOpeningController::class, 'decide'])
            ->whereNumber('correction')->defaults('module', 'customers')->name('openings.corrections.decide');
        Route::patch('/{customer}', [CustomerController::class, 'update'])->name('update');
        Route::prefix('/{customer}/adresler')->whereNumber('address')->name('addresses.')->group(function (): void {
            Route::get('/', [CustomerAddressController::class, 'index'])->name('index');
            Route::get('/yeni', [CustomerAddressController::class, 'form'])->name('create');
            Route::post('/', [CustomerAddressController::class, 'save'])->name('store');
            Route::get('/{address}/duzenle', [CustomerAddressController::class, 'form'])->name('edit');
            Route::patch('/{address}', [CustomerAddressController::class, 'save'])->name('update');
        });
    });

    Route::prefix('/firmalar/{company}/urunler')->whereNumber(['company', 'product'])->name('products.')->group(function (): void {
        Route::get('/', [ProductController::class, 'index'])->name('index');
        Route::get('/aktarim', [CsvImportController::class, 'show'])->defaults('module', 'products')->name('import.show');
        Route::get('/aktarim/sablon', [CsvImportController::class, 'template'])->defaults('module', 'products')->name('import.template');
        Route::post('/aktarim/onizleme', [CsvImportController::class, 'preview'])->defaults('module', 'products')->name('import.preview');
        Route::post('/aktarim/kaydet', [CsvImportController::class, 'commit'])->defaults('module', 'products')->name('import.commit');
        Route::get('/fiyat-onceligi', [PricePriorityController::class, 'show'])->name('priority.show');
        Route::post('/fiyat-onceligi', [PricePriorityController::class, 'store'])->name('priority.store');
        Route::get('/yeni', [ProductController::class, 'form'])->name('create');
        Route::post('/', [ProductController::class, 'save'])->name('store');
        Route::get('/{product}/duzenle', [ProductController::class, 'form'])->name('edit');
        Route::patch('/{product}', [ProductController::class, 'save'])->name('update');
        Route::get('/{product}/fiyatlar', [ProductPriceController::class, 'index'])->name('prices.index');
        Route::post('/{product}/fiyatlar', [ProductPriceController::class, 'store'])->name('prices.store');
    });

    Route::prefix('/firmalar/{company}/tedarikciler')->whereNumber(['company', 'supplier'])->name('suppliers.')->group(function (): void {
        Route::get('/', [SupplierController::class, 'index'])->name('index');
        Route::get('/aktarim', [CsvImportController::class, 'show'])->defaults('module', 'suppliers')->name('import.show');
        Route::get('/aktarim/sablon', [CsvImportController::class, 'template'])->defaults('module', 'suppliers')->name('import.template');
        Route::post('/aktarim/onizleme', [CsvImportController::class, 'preview'])->defaults('module', 'suppliers')->name('import.preview');
        Route::post('/aktarim/kaydet', [CsvImportController::class, 'commit'])->defaults('module', 'suppliers')->name('import.commit');
        Route::get('/yeni', [SupplierController::class, 'form'])->name('create');
        Route::post('/', [SupplierController::class, 'save'])->name('store');
        Route::get('/{supplier}/duzenle', [SupplierController::class, 'form'])->name('edit');
        Route::get('/{supplier}/cari', [SupplierController::class, 'account'])->name('account');
        Route::post('/{supplier}/cari/acilis', [SupplierController::class, 'recordOpening'])->name('openings.store');
        Route::get('/acilis-aktarimi', [AccountOpeningController::class, 'import'])->name('openings.import');
        Route::get('/acilis-aktarimi/sablon', [AccountOpeningController::class, 'template'])->name('openings.template');
        Route::post('/acilis-aktarimi/onizleme', [AccountOpeningController::class, 'preview'])->name('openings.preview');
        Route::post('/acilis-aktarimi/kaydet', [AccountOpeningController::class, 'commit'])->name('openings.commit');
        Route::get('/{supplier}/cari/acilis-duzeltmeleri', [AccountOpeningController::class, 'corrections'])->name('openings.corrections');
        Route::post('/{supplier}/cari/acilis-duzeltmeleri', [AccountOpeningController::class, 'requestCorrection'])->name('openings.corrections.store');
        Route::post('/{supplier}/cari/acilis-duzeltmeleri/{correction}', [AccountOpeningController::class, 'decide'])
            ->whereNumber('correction')->name('openings.corrections.decide');
        Route::post('/{supplier}/cari/odemeler', [SupplierController::class, 'recordPayment'])->name('payments.store');
        Route::post('/{supplier}/cari/avans-mahsuplari', [SupplierController::class, 'applyAdvance'])->name('advances.apply');
        Route::patch('/{supplier}', [SupplierController::class, 'save'])->name('update');
    });

    Route::prefix('/firmalar/{company}/depolar')->whereNumber(['company', 'warehouse'])->name('stock.')->group(function (): void {
        Route::get('/', [WarehouseController::class, 'index'])->name('index');
        Route::post('/', [WarehouseController::class, 'store'])->name('store');
        Route::get('/{warehouse}', [WarehouseController::class, 'show'])->name('show');
        Route::post('/{warehouse}/hareket', [WarehouseController::class, 'record'])->name('record');
        Route::get('/{warehouse}/mal-alimlari', [StockPurchaseController::class, 'index'])->name('purchases.index');
        Route::post('/{warehouse}/mal-alimlari', [StockPurchaseController::class, 'store'])->name('purchases.store');
        Route::get('/{warehouse}/mal-alimlari/{purchase}', [StockPurchaseController::class, 'show'])->whereNumber('purchase')->name('purchases.show');
        Route::get('/{warehouse}/mal-alimlari/{purchase}/iadeler', [StockSupplierReturnController::class, 'index'])->whereNumber('purchase')->name('supplier_returns.index');
        Route::post('/{warehouse}/mal-alimlari/{purchase}/iadeler', [StockSupplierReturnController::class, 'store'])->whereNumber('purchase')->name('supplier_returns.store');
        Route::post('/{warehouse}/mal-alimlari/{purchase}/iadeler/{return}/karar', [StockSupplierReturnController::class, 'decide'])
            ->whereNumber(['purchase', 'return'])->name('supplier_returns.decide');
        Route::get('/stok-esikleri', [StockThresholdController::class, 'index'])->name('thresholds.company');
        Route::post('/stok-esikleri', [StockThresholdController::class, 'update'])->name('thresholds.company.update');
        Route::get('/{warehouse}/stok-esikleri', [StockThresholdController::class, 'index'])->name('thresholds.warehouse');
        Route::post('/{warehouse}/stok-esikleri', [StockThresholdController::class, 'update'])->name('thresholds.warehouse.update');
        Route::get('/{warehouse}/sayimlar', [StockCountController::class, 'index'])->name('counts.index');
        Route::post('/{warehouse}/sayimlar', [StockCountController::class, 'store'])->name('counts.store');
        Route::post('/{warehouse}/sayimlar/{count}/karar', [StockCountController::class, 'decide'])->whereNumber('count')->name('counts.decide');
        Route::get('/eksi-stok', [StockShortageController::class, 'index'])->name('shortages.index');
        Route::post('/{warehouse}/eksi-stok', [StockShortageController::class, 'store'])->name('shortages.store');
        Route::post('/eksi-stok/{shortage}/karar', [StockShortageController::class, 'decide'])->whereNumber('shortage')->name('shortages.decide');
        Route::post('/eksi-stok/{shortage}/kesinlestir', [StockShortageController::class, 'settle'])->whereNumber('shortage')->name('shortages.settle');
    });

    Route::prefix('/firmalar/{company}/araclar')->whereNumber(['company', 'vehicle'])->name('vehicles.')->group(function (): void {
        Route::get('/', [VehicleController::class, 'index'])->name('index');
        Route::get('/yeni', [VehicleController::class, 'form'])->name('create');
        Route::post('/', [VehicleController::class, 'save'])->name('store');
        Route::get('/{vehicle}/duzenle', [VehicleController::class, 'form'])->name('edit');
        Route::patch('/{vehicle}', [VehicleController::class, 'save'])->name('update');
    });

    Route::prefix('/firmalar/{company}/dagitim-planlari')->whereNumber(['company', 'deliveryRun'])->name('delivery_runs.')->group(function (): void {
        Route::get('/', [DeliveryRunController::class, 'index'])->name('index');
        Route::get('/yeni', [DeliveryRunController::class, 'form'])->name('create');
        Route::post('/', [DeliveryRunController::class, 'save'])->name('store');
        Route::get('/{deliveryRun}/duzenle', [DeliveryRunController::class, 'form'])->name('edit');
        Route::patch('/{deliveryRun}', [DeliveryRunController::class, 'save'])->name('update');
        Route::post('/{deliveryRun}/baslat', [DeliveryRunController::class, 'start'])->name('start');
        Route::post('/{deliveryRun}/tamamla', [DeliveryRunController::class, 'complete'])->name('complete');
        Route::post('/{deliveryRun}/iptal', [DeliveryRunController::class, 'cancel'])->name('cancel');
    });
    Route::get('/firmalar/{company}/dagitici/seferler', [DeliveryRunController::class, 'distributorRuns'])->whereNumber('company')->name('delivery_runs.distributor');
    Route::post('/firmalar/{company}/dagitici/siparisler/{order}/durum', [DeliveryRunController::class, 'updateDistributorOrder'])->whereNumber(['company', 'order'])->name('delivery_runs.distributor.order.update');

    Route::prefix('/firmalar/{company}/kasa-banka')->whereNumber(['company', 'payment'])->name('treasury.')->group(function (): void {
        Route::get('/', [TreasuryController::class, 'index'])->name('index');
        Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
        Route::prefix('/pos/{receipt}/iadeler')->whereNumber(['receipt', 'refund'])->name('pos.refunds.')->group(function (): void {
            Route::get('/', [PosRefundController::class, 'index'])->name('index');
            Route::post('/', [PosRefundController::class, 'store'])->name('store');
            Route::post('/{refund}/karar', [PosRefundController::class, 'decide'])->name('decide');
            Route::post('/{refund}/teyit', [PosRefundController::class, 'confirm'])->name('confirm');
        });
        Route::post('/pos/{receipt}/banka-gecisi', [PosController::class, 'settle'])->whereNumber('receipt')->name('pos.settle');
        Route::post('/hesaplar', [TreasuryController::class, 'store'])->name('accounts.store');
        Route::get('/hesaplar/{account}', [TreasuryController::class, 'statement'])->whereNumber('account')->name('statement');
        Route::post('/hesaplar/{account}/hareketler', [TreasuryController::class, 'recordMovement'])->whereNumber('account')->name('movements.store');
        Route::get('/hesaplar/{account}/sayimlar', [TreasuryCashCountController::class, 'index'])->whereNumber('account')->name('cash_counts.index');
        Route::post('/hesaplar/{account}/sayimlar', [TreasuryCashCountController::class, 'store'])->whereNumber('account')->name('cash_counts.store');
        Route::post('/hesaplar/{account}/sayimlar/{count}/karar', [TreasuryCashCountController::class, 'decide'])
            ->whereNumber(['account', 'count'])->name('cash_counts.decide');
        Route::get('/donemler', [TreasuryController::class, 'periods'])->name('periods.index');
        Route::post('/donemler', [TreasuryController::class, 'changePeriod'])->name('periods.change');
        Route::get('/hesaplar/{account}/acilis-duzeltmeleri', [TreasuryController::class, 'corrections'])->whereNumber('account')->name('corrections.index');
        Route::post('/hesaplar/{account}/acilis-duzeltmeleri', [TreasuryController::class, 'requestCorrection'])->whereNumber('account')->name('corrections.store');
        Route::post('/hesaplar/{account}/acilis-duzeltmeleri/{correction}/karar', [TreasuryController::class, 'decideCorrection'])
            ->whereNumber(['account', 'correction'])->name('corrections.decide');
        Route::post('/odemeler/{payment}/eslestir', [TreasuryController::class, 'link'])->name('payments.link');
    });

    Route::prefix('/firmalar/{company}/giderler')->whereNumber(['company', 'expense'])->name('expenses.')->group(function (): void {
        Route::get('/', [ExpenseController::class, 'index'])->name('index');
        Route::post('/', [ExpenseController::class, 'store'])->name('store');
        Route::post('/turler', [ExpenseController::class, 'category'])->name('categories.store');
        Route::get('/{expense}', [ExpenseController::class, 'show'])->name('show');
        Route::post('/{expense}/odemeler', [ExpenseController::class, 'pay'])->name('payments.store');
        Route::get('/{expense}/belge', [ExpenseController::class, 'download'])->name('document');
        Route::get('/{expense}/odemeler/{payment}/belge', [ExpenseController::class, 'download'])->whereNumber('payment')->name('payments.document');
    });

    Route::get('/firmalar/{company}/gecmis', [CompanyHistoryController::class, 'index'])
        ->whereNumber('company')->name('management.history');
    Route::get('/firmalar/{company}/gecmis/veri', [CompanyHistoryController::class, 'data'])
        ->whereNumber('company')->name('management.history.data');
    Route::patch('/firmalar/{company}/ad', [CompanyHistoryController::class, 'rename'])
        ->whereNumber('company')->name('management.rename');
});
