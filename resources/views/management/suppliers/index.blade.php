@extends('management.layout')
@section('title', 'Tedarikçiler')

@section('content')
    <a href="{{ route('management.dashboard', $company) }}">Yönetim ekranına dön</a>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 my-3">
        <h1 class="h3 mb-0">Tedarikçiler</h1>
        <a class="btn btn-primary" href="{{ route('suppliers.create', $company) }}">Tedarikçi ekle</a>
    </div>
    <p><a href="{{ route('suppliers.import.show', $company) }}">Dosyadan tedarikçi aktar</a></p>
    @if ($canImportOpenings)
        <p><a href="{{ route('suppliers.openings.import', $company) }}">Açılış bakiyelerini dosyadan aktar</a></p>
    @endif
    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Ad veya unvan</th><th scope="col">Telefon</th><th scope="col">Vade</th><th scope="col">Durum</th><th scope="col">İşlem</th></tr></thead>
            <tbody>
                @forelse ($suppliers as $supplier)
                    <tr>
                        <td>{{ $supplier->name }} <span class="text-body-secondary">Sıra No {{ $supplier->id }}</span></td>
                        <td>{{ $supplier->phone ?: '—' }}</td>
                        <td>{{ $supplier->payment_term_days === null ? '—' : $supplier->payment_term_days.' gün' }}</td>
                        <td>{{ $supplier->active ? 'Etkin' : 'Pasif' }}</td>
                        <td>
                            <a href="{{ route('suppliers.edit', [$company, $supplier->id]) }}">Düzenle<span class="visually-hidden"> {{ $supplier->name }}</span></a>
                            @if ($canViewAccount)
                                <a class="ms-2" href="{{ route('suppliers.account', [$company, $supplier->id]) }}">Cari hesap<span class="visually-hidden"> {{ $supplier->name }}</span></a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">Henüz tedarikçi kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($suppliers->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $suppliers->previousPageUrl() }}">Önceki</a> @endif
    @if ($suppliers->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $suppliers->nextPageUrl() }}">Sonraki</a> @endif
@endsection



