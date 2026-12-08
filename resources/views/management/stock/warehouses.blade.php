@extends('management.layout')
@section('title', 'Depolar ve stok')

@section('content')
    <a href="{{ route('management.dashboard', $company) }}">Yönetim ekranına dön</a>
    <h1 class="h3 my-3">Depolar ve stok</h1>
    <a class="btn btn-outline-secondary mb-3" href="{{ route('stock.thresholds.company', $company) }}">İşletme stok eşikleri</a>
    <a class="btn btn-outline-secondary mb-3" href="{{ route('stock.shortages.index', $company) }}">Eksi stok talepleri</a>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    <form method="post" action="{{ route('stock.store', $company) }}" class="mb-3">
        @csrf
        <label class="form-label" for="warehouse-name">Depo adı</label>
        <input class="form-control mb-2" id="warehouse-name" name="name" maxlength="120" value="{{ old('name') }}" required>
        @error('name') <p class="text-danger" role="alert">{{ $message }}</p> @enderror
        <button class="btn btn-primary">Depo ekle</button>
    </form>
    <div class="list-group mb-3">
        @forelse ($warehouses as $warehouse)
            <a class="list-group-item list-group-item-action" href="{{ route('stock.show', [$company, $warehouse->id]) }}">
                {{ $warehouse->name }} <span class="text-body-secondary">· Sıra No {{ $warehouse->id }}</span>
            </a>
        @empty
            <p>Henüz depo yok.</p>
        @endforelse
    </div>
    @if ($warehouses->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $warehouses->previousPageUrl() }}">Önceki</a> @endif
    @if ($warehouses->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $warehouses->nextPageUrl() }}">Sonraki</a> @endif
@endsection
