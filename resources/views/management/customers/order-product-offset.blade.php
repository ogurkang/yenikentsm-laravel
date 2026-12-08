@extends('management.layout')
@section('title', 'Ürün iadesini siparişe mahsup et')
@section('content')
    @php($money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)).' TL')
    <a href="{{ route('customers.orders.returns.index', [$company, $customer, $order]) }}">Ürün iadelerine dön</a>
    <h1 class="h3 my-3">Yeni siparişe mahsup</h1>
    <p>{{ $entry->product_name }} · {{ $entry->quantity }} adet · İade {{ $returnId }}</p>
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($targets?->isNotEmpty())
        <dl>
            <dt>Kaynak teslimat borcundan düşülecek</dt><dd>{{ $money($quote['amount'] - $quote['payout']) }}</dd>
            <dt>Yeni siparişe aktarılacak</dt><dd>{{ $money($quote['payout']) }}</dd>
        </dl>
        <form class="row g-2 mb-3" method="post" action="{{ route('customers.orders.returns.offset.store', [$company, $customer, $order, $returnId]) }}">
            @csrf
            <input type="hidden" name="expected_cents" value="{{ $quote['amount'] }}">
            <input type="hidden" name="expected_offset" value="{{ $quote['payout'] }}">
            <label class="col-md-6 form-label">Hedef sipariş
                <select class="form-select" name="offset_order" required>
                    <option value="">Seçin</option>
                    @foreach ($targets as $target)
                        <option value="{{ $target->id }}" @selected(old('offset_order') == $target->id)>Sipariş {{ $target->id }} · {{ \Illuminate\Support\Carbon::parse($target->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y') }} · {{ $money($target->remaining_cents) }} kalan</option>
                    @endforeach
                </select>
            </label>
            <label class="col-md-6 form-label">Mahsup gerekçesi
                <input class="form-control" name="credit_reason" maxlength="500" value="{{ old('credit_reason') }}" required>
            </label>
            <p class="col-12">Teslim edilmemiş siparişlerde mahsup, teslimat kaydedildikçe uygulanır.</p>
            <div class="col-12"><button class="btn btn-primary">Mahsubu kaydet</button></div>
        </form>
        @if ($targets->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $targets->previousPageUrl() }}">Önceki siparişler</a>@endif
        @if ($targets->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $targets->nextPageUrl() }}">Sonraki siparişler</a>@endif
    @elseif ($targets !== null)
        <p>Bu müşterinin mahsup tutarını karşılayan daha yeni bir siparişi yok.</p>
    @else
        <p>Mahsup için onaylı bir ürün iadesi ve kaynak teslimatta kullanılabilir nakit veya banka tahsilatı gerekiyor.</p>
    @endif
@endsection
