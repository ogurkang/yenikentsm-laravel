@extends('management.layout')
@section('title', 'Ürünler')

@section('content')
    <a href="{{ route('management.dashboard', $company) }}">Yönetim ekranına dön</a>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 my-3">
        <h1 class="h3 mb-0">Ürünler</h1>
        <a class="btn btn-primary" href="{{ route('products.create', $company) }}">Ürün ekle</a>
    </div>
    <p><a href="{{ route('products.priority.show', $company) }}">Firma fiyat önceliği</a></p>
    <p><a href="{{ route('products.import.show', $company) }}">Dosyadan ürün aktar</a></p>
    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Ürün</th><th scope="col">Tedarikçi</th><th scope="col">Ambalaj</th><th scope="col">Paket içi adet</th><th scope="col">KDV</th><th scope="col">Durum</th><th scope="col">İşlem</th></tr></thead>
            <tbody>
                @forelse ($products as $product)
                    <tr>
                        <td>{{ $product->name }} <span class="text-body-secondary">Sıra No {{ $product->id }}</span></td><td>{{ $product->supplier_name }}</td>
                        <td>{{ $product->packaging ?: '—' }}</td><td>{{ $product->units_per_pack }}</td>
                        <td>%{{ str_replace('.', ',', $product->vat_rate) }}</td><td>{{ $product->active ? 'Etkin' : 'Pasif' }}</td>
                        <td><a href="{{ route('products.edit', [$company, $product->id]) }}">Düzenle<span class="visually-hidden"> {{ $product->name }}</span></a> <a class="ms-2" href="{{ route('products.prices.index', [$company, $product->id]) }}">Fiyatlar<span class="visually-hidden"> {{ $product->name }}</span></a></td>
                    </tr>
                @empty
                    <tr><td colspan="7">Henüz ürün kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($products->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $products->previousPageUrl() }}">Önceki</a> @endif
    @if ($products->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $products->nextPageUrl() }}">Sonraki</a> @endif
@endsection





