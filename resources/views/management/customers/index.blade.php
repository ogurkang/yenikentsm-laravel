@extends('management.layout')
@section('title', 'Müşteriler')

@section('content')
    <a href="{{ route('management.dashboard', $company) }}">Yönetim ekranına dön</a>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 my-3">
        <h1 class="h3 mb-0">Müşteriler</h1>
        <a class="btn btn-primary" href="{{ route('customers.create', $company) }}">Müşteri ekle</a>
    </div>
    <p><a href="{{ route('customers.import.show', $company) }}">Dosyadan müşteri aktar</a></p>
    @if ($canViewOrders)
        <p><a href="{{ route('customers.orders.pending', $company) }}">Teslimat bekleyen ürünler</a></p>
    @endif
    @if ($canImportOpenings)
        <p><a href="{{ route('customers.openings.import', $company) }}">Açılış bakiyelerini dosyadan aktar</a></p>
    @endif
    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    <div class="table-responsive">
        <table class="table align-middle" id="customer-table" data-source="{{ route('customers.data', $company) }}">
            <thead><tr><th scope="col">Ad veya unvan</th><th scope="col">Tür</th><th scope="col">Telefon</th><th scope="col">Grup</th><th scope="col">Durum</th><th scope="col">İşlem</th></tr></thead>
            <tbody>
                @foreach ($customers as $customer)
                    <tr>
                        <td>{{ $customer->name }}</td>
                        <td>{{ $customer->type === 'individual' ? 'Bireysel' : 'Kurumsal' }}</td>
                        <td>{{ $customer->phone ?: '—' }}</td>
                        <td>{{ $customer->group_name ?: '—' }}</td>
                        <td>{{ $customer->active ? 'Etkin' : 'Pasif' }}</td>
                        <td>@include('management.customers.actions')</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div id="customers-fallback">
    @if ($customers->isEmpty())
        <p>Henüz müşteri kaydı yok.</p>
    @endif
    @if ($customers->previousPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $customers->previousPageUrl() }}">Önceki</a>
    @endif
    @if ($customers->nextPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $customers->nextPageUrl() }}">Sonraki</a>
    @endif
    </div>
@endsection





