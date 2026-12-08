<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'reports.view');
        [$from, $to] = $this->period($request);
        $metrics = $this->metrics($company, $from, $to);

        return view('management.reports.index', compact('company', 'from', 'to', 'metrics'));
    }

    public function export(Request $request, int $company): StreamedResponse|View
    {
        $this->authorization->authorize($request->user(), $company, 'reports.view');
        $data = $request->validate(['from' => ['required', BusinessDate::STORAGE_RULE], 'to' => ['required', BusinessDate::STORAGE_RULE], 'format' => ['required', 'in:csv,print']]);
        $metrics = $this->metrics($company, $data['from'], $data['to']);
        if ($data['format'] === 'print') {
            return view('management.reports.print', ['company' => $company, 'from' => $data['from'], 'to' => $data['to'], 'metrics' => $metrics]);
        }

        $from = $data['from'];
        $to = $data['to'];

        return response()->streamDownload(function () use ($metrics, $from, $to): void {
            echo "\xEF\xBB\xBF";
            $handle = fopen('php://output', 'wb');
            fputcsv($handle, ['Yenikent Su Market raporu', $from, $to], ';');
            fputcsv($handle, ['Gösterge', 'Değer'], ';');
            fputcsv($handle, ['Teslimat satışları (TL)', number_format($metrics['sales_cents'] / 100, 2, ',', '.')], ';');
            fputcsv($handle, ['Tahsilatlar (TL)', number_format($metrics['collections_cents'] / 100, 2, ',', '.')], ';');
            fputcsv($handle, ['Giderler (TL)', number_format($metrics['expenses_cents'] / 100, 2, ',', '.')], ';');
            fputcsv($handle, ['Brüt kâr (TL)', number_format($metrics['gross_profit_cents'] / 100, 2, ',', '.')], ';');
            fputcsv($handle, ['Teslimat adedi', $metrics['delivery_count']], ';');
            fputcsv($handle, [], ';');
            fputcsv($handle, ['Tarih', 'Satış (TL)', 'Teslimat adedi'], ';');
            foreach ($metrics['daily_sales'] as $day) {
                fputcsv($handle, [$day->day, number_format((int) $day->gross_cents / 100, 2, ',', '.'), $day->delivery_count], ';');
            }
            fclose($handle);
        }, 'yenikent-rapor-'.$data['from'].'-'.$data['to'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{sales_cents: int, collections_cents: int, expenses_cents: int, gross_profit_cents: int, delivery_count: int, daily_sales: Collection} */
    private function metrics(int $company, string $from, string $to): array
    {
        $deliveries = DB::table('order_deliveries')->where('company_id', $company)->whereBetween('delivered_on', [$from, $to]);
        $sales = (clone $deliveries)->sum('gross_cents');
        $costCents = (int) round((float) (clone $deliveries)->sum(DB::raw('cost * 100')));
        $collections = DB::table('customer_collections')->where('company_id', $company)->whereBetween('collection_date', [$from, $to])->sum('amount_cents');
        $expenses = DB::table('expenses')->where('company_id', $company)->whereBetween('expense_date', [$from, $to])->sum('amount_cents');
        $dailySales = (clone $deliveries)->select('delivered_on as day')->selectRaw('SUM(gross_cents) as gross_cents')->selectRaw('COUNT(*) as delivery_count')->groupBy('delivered_on')->orderBy('delivered_on')->get();

        return ['sales_cents' => (int) $sales, 'collections_cents' => (int) $collections, 'expenses_cents' => (int) $expenses,
            'gross_profit_cents' => (int) $sales - $costCents - (int) $expenses, 'delivery_count' => (clone $deliveries)->count(), 'daily_sales' => $dailySales];
    }

    /** @return array{0: string, 1: string} */
    private function period(Request $request): array
    {
        $data = $request->validate(['from' => ['nullable', BusinessDate::STORAGE_RULE], 'to' => ['nullable', BusinessDate::STORAGE_RULE]]);
        $today = Carbon::today('Europe/Istanbul');
        $from = $data['from'] ?? $today->copy()->startOfMonth()->toDateString();
        $to = $data['to'] ?? $today->toDateString();

        return [$from, $to];
    }
}
