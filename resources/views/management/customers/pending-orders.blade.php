@extends('management.layout')
@section('title', $name.' · Bekleyen siparişler')
@section('content')
    <a href="{{ route('customers.orders.pending', $company) }}">Teslimat bekleyen ürünlere dön</a>
    <h1 class="h3 my-3">{{ $name }} · Bekleyen siparişler</h1>
    <table class="table">
        <thead><tr><th scope="col">Sıra No</th><th scope="col">Müşteri</th><th scope="col">Sipariş No</th><th scope="col">Bekleyen adet</th></tr></thead>
        <tbody>
            @forelse ($orders as $order)
                <tr>
                    <td>{{ $orders->firstItem() + $loop->index }}</td><td>{{ $order->name }}</td>
                    <td><a href="{{ route('customers.orders.show', [$company, $order->customer_id, $order->order_id]) }}">{{ $order->order_id }}</a></td>
                    <td>{{ $order->pending_quantity }}</td>
                </tr>
            @empty
                <tr><td colspan="4">Bu ürün için teslimat bekleyen sipariş yok.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if ($orders->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $orders->previousPageUrl() }}">Önceki</a>@endif
    @if ($orders->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $orders->nextPageUrl() }}">Sonraki</a>@endif
@endsection
