@extends('management.layout')
@section('title', 'Müşteri adresleri')

@section('content')
    <a href="{{ route('customers.index', $company) }}">Müşterilere dön</a>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 my-3">
        <h1 class="h3 mb-0">{{ $record->name }} · Adresler</h1>
        <a class="btn btn-primary" href="{{ route('customers.addresses.create', [$company, $customer]) }}">Adres ekle</a>
    </div>
    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    <div class="list-group mb-3">
        @forelse ($addresses as $address)
            <div class="list-group-item">
                <h2 class="h5">{{ $address->label }}</h2>
                <p class="mb-2">{{ implode(', ', array_filter([$address->neighborhood, $address->street, $address->building, $address->unit, $address->district, $address->province], fn ($part) => $part !== null && $part !== '')) }}</p>
                @if ($address->directions)<p class="mb-2">{{ $address->directions }}</p>@endif
                @if ($address->delivery_note)<p class="mb-2">Teslimat notu: {{ $address->delivery_note }}</p>@endif
                <a href="{{ route('customers.addresses.edit', [$company, $customer, $address->id]) }}">Düzenle</a>
                @if ($address->latitude !== null && $address->longitude !== null)
                    <a class="ms-2" href="https://yandex.com/maps/?pt={{ rawurlencode($address->longitude.','.$address->latitude) }}&amp;z=16" target="_blank" rel="noopener noreferrer">Haritada aç<span class="visually-hidden"> {{ $address->label }}</span></a>
                @endif
                <a class="btn btn-sm btn-outline-secondary ms-2" href="{{ route('customers.history', ['company' => $company, 'customer' => $customer, 'address' => $address->id]) }}" aria-label="{{ $address->label }} işlem geçmişi" title="İşlem geçmişi">&#128339;</a>
            </div>
        @empty
            <p>Henüz adres kaydı yok.</p>
        @endforelse
    </div>
    @if ($addresses->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $addresses->previousPageUrl() }}">Önceki</a> @endif
    @if ($addresses->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $addresses->nextPageUrl() }}">Sonraki</a> @endif
@endsection
