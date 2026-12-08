<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\ProductPricing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class PricePriorityController extends Controller
{
    private const SOURCES = [
        'customer' => 'Müşteriye özel',
        'group' => 'Gruba özel',
        'channel' => 'Satış türü (perakende veya toptan)',
        'general' => 'Genel',
    ];

    public function show(Request $request, int $company, CompanyAuthorization $authorization): View
    {
        $authorization->authorize($request->user(), $company, 'products.prices.priority');
        $priority = $this->current($company);

        return view('management.products.priority', ['company' => $company, 'priority' => $priority, 'sources' => self::SOURCES]);
    }

    public function store(Request $request, int $company, CompanyAuthorization $authorization): RedirectResponse
    {
        $actor = $request->user();
        $authorization->authorize($actor, $company, 'products.prices.priority');
        $priority = $request->validate([
            'priority' => ['required', 'array', 'list', 'size:4'],
            'priority.*' => ['required', 'string', 'distinct:strict', 'in:customer,group,channel,general'],
        ], ['priority.*.distinct' => 'Her fiyat türünü yalnızca bir kez seçin.'])['priority'];

        DB::transaction(function () use ($actor, $company, $priority): void {
            abort_if(DB::table('companies')->where('id', $company)->lockForUpdate()->value('id') === null, 404);
            if ($this->current($company) !== $priority) {
                DB::table('company_price_priorities')->insert([
                    'company_id' => $company,
                    'actor_id' => $actor->id,
                    'priority' => json_encode($priority, JSON_THROW_ON_ERROR),
                    'effective_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
            }
        }, attempts: 3);

        return redirect()->route('products.priority.show', $company)->with('status', 'Fiyat önceliği kaydedildi.');
    }

    private function current(int $company): array
    {
        $stored = DB::table('company_price_priorities')->where('company_id', $company)
            ->orderByDesc('effective_at')->orderByDesc('id')->value('priority');

        return $stored === null ? ProductPricing::DEFAULT_PRIORITY : json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
    }
}
