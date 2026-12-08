@extends('management.layout')
@section('title', 'Ürün fiyatları')

@section('content')
    <a href="{{ route('products.index', $company) }}">Ürünlere dön</a>
    <h1 class="h3 my-3">{{ $name }} · Fiyatlar</h1>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    @php
        $format = static function (string $amount): string {
            [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
            return $whole.','.str_pad($fraction, 2, '0').' TL';
        };
    @endphp
    <dl class="row">
        @foreach ($types as $key => $label)
            <dt class="col-6 col-md-2">{{ $label }}</dt>
            <dd class="col-6 col-md-2">{{ $current[$key] ? $format((string) $current[$key]->amount) : '—' }}</dd>
        @endforeach
    </dl>
    <form class="row g-3 align-items-end my-3" method="post" action="{{ route('products.prices.store', [$company, $product]) }}">
        @csrf
        <div class="col-sm-auto">
            <label class="form-label" for="price-type">Fiyat türü</label>
            <select class="form-select" id="price-type" name="price_type" required>
                @foreach ($types + ['customer' => 'Müşteriye özel', 'group' => 'Gruba özel'] as $key => $label)<option value="{{ $key }}" @selected(old('price_type') === $key)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="col-sm-auto">
            <label class="form-label" for="amount">İlk kademenin birim fiyatı (TL)</label>
            <input class="form-control" id="amount" name="amount" inputmode="decimal" maxlength="13" value="{{ old('amount') }}" required>
        </div>
        <div class="col-12">
            <label class="form-label" for="bands">Sonraki miktar kademeleri (isteğe bağlı)</label>
            <textarea class="form-control" id="bands" name="bands" rows="3" maxlength="1000" aria-describedby="bands-help">{{ old('bands') }}</textarea>
            <div id="bands-help" class="form-text">Her satıra başlangıç adedi ve birim fiyat yazın. Örneğin «11 = 90,00», 11. adetten itibaren geçerlidir. Alanı boş bırakırsanız yeni fiyat tüm adetlere uygulanır.</div>
        </div>
        <div class="col-12 col-md-6">
            <label class="form-label" for="customer-id">Müşteri Sıra No (müşteriye özel fiyat için)</label>
            <input class="form-control" id="customer-id" name="customer_id" type="number" min="1" value="{{ old('customer_id') }}">
        </div>
        <div class="col-12 col-md-6">
            <label class="form-label" for="group-name">Grup adı (gruba özel fiyat için)</label>
            <input class="form-control" id="group-name" name="group_name" maxlength="100" value="{{ old('group_name') }}">
        </div>
        <div class="col-sm-auto"><button class="btn btn-primary">Fiyatı kaydet</button></div>
    </form>
    <h2 class="h5 mt-4">Fiyat geçmişi</h2>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Geçerlilik zamanı</th><th scope="col">Tür</th><th scope="col">Tutar</th><th scope="col">İşlemi yapan</th></tr></thead>
            <tbody>
                @forelse ($history as $entry)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($entry->effective_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i:s') }}</td>
                        <td>{{ $entry->customer_id !== null ? 'Müşteri Sıra No '.$entry->customer_id : ($entry->group_name !== null ? 'Grup · '.$entry->group_name : $types[$entry->price_type]) }}</td>
                                                <td>
                            {{ $format((string) $entry->amount) }}
                            @if (isset($bandsByPrice[$entry->id]))
                                <ul class="mb-0">
                                    @foreach ($bandsByPrice[$entry->id] as $band)
                                        <li>{{ $band->starts_at }}. adetten itibaren {{ $format((string) $band->amount) }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </td>
                        <td>{{ $entry->actor_name }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">Henüz fiyat kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($history->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $history->previousPageUrl() }}">Önceki</a> @endif
    @if ($history->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $history->nextPageUrl() }}">Sonraki</a> @endif
@endsection



