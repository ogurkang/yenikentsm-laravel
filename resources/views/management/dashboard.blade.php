@extends('management.layout')
@section('title', 'Yönetim')

@section('content')
    <div class="market-overview mb-4">
        <div>
            <a class="market-back-link" href="{{ route('companies.index') }}">‹ Firmalara dön</a>
            <h1 class="mt-2 mb-0">{{ $companyName }}</h1>
        </div>
        <a class="btn btn-outline-light btn-sm" href="{{ route('management.history', $company) }}" aria-label="Firma işlem geçmişi" title="İşlem geçmişi">
            <span aria-hidden="true">&#128339;</span> İşlem geçmişi
        </a>
    </div>

    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif

    <div class="row g-3 mb-4">
        <div class="col-md-4"><div class="card card-body h-100"><small>Bu ay satış</small><strong class="fs-4">{{ number_format($dashboardSalesCents / 100, 2, ',', '.') }} TL</strong></div></div>
        <div class="col-md-4"><div class="card card-body h-100"><small>Bu ay tahsilat</small><strong class="fs-4">{{ number_format($dashboardCollectionsCents / 100, 2, ',', '.') }} TL</strong></div></div>
        <div class="col-md-4"><div class="card card-body h-100"><small>Bu ay gider</small><strong class="fs-4">{{ number_format($dashboardExpensesCents / 100, 2, ',', '.') }} TL</strong></div></div>
    </div>
    <p class="text-muted small">Dönem: {{ $dashboardPeriodFrom }} – {{ $dashboardPeriodTo }}</p>

    @if ($canViewReports)
        <p><a class="btn btn-outline-primary" href="{{ route('reports.index', $company) }}">Ayrıntılı raporlara git</a></p>
    @endif

    @if ($criticalStockCount > 0)
        <div class="alert alert-warning mb-4" role="status">
            <a class="alert-link" href="{{ route('stock.thresholds.company', ['company' => $company, 'kritik' => 1]) }}">
                İşletme genelinde {{ $criticalStockCount }} ürün kritik stok seviyesinde.
            </a>
        </div>
    @endif

@endsection
