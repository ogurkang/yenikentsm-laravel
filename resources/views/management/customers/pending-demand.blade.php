@extends('management.layout')
@section('title', 'Teslimat bekleyen ürünler')
@section('content')
    <a href="{{ route('customers.index', $company) }}">Müşterilere dön</a>
    <h1 class="h3 my-3">Teslimat bekleyen ürünler</h1>
    <form method="get" class="mb-3">
        <label class="form-label" for="product-search">Ürün adı</label>
        <div class="input-group">
            <input class="form-control" id="product-search" name="q" maxlength="100" value="{{ $search }}">
            <button class="btn btn-outline-primary">Ara</button>
        </div>
    </form>
    <table class="table">
        <thead><tr><th scope="col">Sıra No</th><th scope="col">Ürün</th><th scope="col">Bekleyen adet</th><th scope="col">Siparişler</th></tr></thead>
        <tbody>
            @forelse ($products as $product)
                <tr><td>{{ $products->firstItem() + $loop->index }}</td><td>{{ $product->name }}</td><td>{{ $product->pending_quantity }}</td>
                    <td><a href="{{ route('customers.orders.pending.product', [$company, $product->id]) }}">Siparişleri gör<span class="visually-hidden"> · {{ $product->name }}</span></a></td></tr>
            @empty
                <tr><td colspan="4">{{ $search === '' ? 'Teslimat bekleyen ürün yok.' : 'Aramanızla eşleşen bekleyen ürün yok.' }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @if ($products->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $products->previousPageUrl() }}">Önceki</a>@endif
    @if ($products->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $products->nextPageUrl() }}">Sonraki</a>@endif
@endsection
