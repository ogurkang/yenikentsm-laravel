@extends('management.layout')
@section('title', 'Ürün POS iadesi')
@section('content')
    @php
        $args = [$company, $customer, $order, $returnId];
        $money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)).' TL';
        $time = static fn ($value) => \Illuminate\Support\Carbon::parse($value, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i');
    @endphp
    <a href="{{ route('customers.orders.returns.index', [$company, $customer, $order]) }}">Ürün iadelerine dön</a>
    <h1 class="h3 my-3">Ürün POS iadesi</h1>
    <p>{{ $item->product_name }} · {{ $item->quantity }} adet · İade {{ $returnId }}</p>
    @if (session('status'))<p class="alert alert-success" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canStart)
        @if ($receipts?->isNotEmpty())
            <form class="row g-2 mb-4" method="post" action="{{ route('customers.orders.returns.pos.approve', $args) }}">
                @csrf
                <input type="hidden" name="operation" value="{{ old('operation', (string) \Illuminate\Support\Str::uuid()) }}">
                <input type="hidden" name="expected_cents" value="{{ $quote['amount'] }}">
                <input type="hidden" name="expected_payout" value="{{ $quote['payout'] }}">
                @if ($quote['amount'] > $quote['payout'])
                    <p class="col-12 mb-0">Borçtan düşülecek {{ $money($quote['amount'] - $quote['payout']) }} · Karta iade edilecek {{ $money($quote['payout']) }}</p>
                @endif
                <label class="col-md-5 form-label">POS tahsilatı
                    <select class="form-select" name="pos_receipt" required>
                        <option value="">Seçin</option>
                        @foreach ($receipts as $receipt)
                            <option value="{{ $receipt->id }}" @selected(old('pos_receipt') == $receipt->id)>{{ $receipt->terminal }} · {{ $receipt->transaction_reference }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="col-md-5 form-label">Onay gerekçesi
                    <input class="form-control" name="reason" maxlength="500" value="{{ old('reason') }}" required>
                </label>
                <div class="col-12"><button class="btn btn-primary">{{ $money($quote['payout']) }} POS iadesini onayla</button></div>
            </form>
            @if ($receipts->previousPageUrl())<a class="btn btn-outline-secondary mb-3" href="{{ $receipts->previousPageUrl() }}">Önceki tahsilatlar</a>@endif
            @if ($receipts->nextPageUrl())<a class="btn btn-outline-secondary mb-3" href="{{ $receipts->nextPageUrl() }}">Sonraki tahsilatlar</a>@endif
        @else
            <p>Karta dönecek tutarı karşılayan bir POS tahsilatı gerekiyor. İade bedelini ve teslimatın ödemelerini kontrol edin.</p>
        @endif
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">POS tahsilatı</th><th scope="col">Tutar</th><th scope="col">Durum</th><th scope="col">Geçmiş</th>@if ($canConfirm || $canApprove)<th scope="col">İşlem</th>@endif</tr></thead>
            <tbody>
                @forelse ($history as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        <td>{{ $entry->terminal }} · {{ $entry->transaction_reference }}</td>
                        <td>
                            {{ $money($entry->amount_cents) }} POS
                            @if ($entry->debt_cents > 0)<div>{{ $money($entry->debt_cents) }} cari mahsup</div>@endif
                        </td>
                        <td>{{ match (true) { $entry->credit_id !== null => 'Sağlayıcı teyit etti', $entry->cancelled_at !== null => 'Onay iptal edildi', default => 'Sağlayıcı teyidi bekleniyor' } }}</td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                            <div>Onay · {{ $entry->approver_name }} · {{ $time($entry->approved_at) }} · {{ $entry->reason }}</div>
                            @if ($entry->cancelled_at)
                                <div>İptal · {{ $entry->canceller_name }} · {{ $time($entry->cancelled_at) }} · {{ $entry->cancellation_reason }}</div>
                            @endif
                            @if ($entry->credited_on)
                                <div>Teyit · {{ $entry->confirmer_name }} · {{ \Illuminate\Support\Carbon::parse($entry->credited_on)->format('d.m.Y') }} · {{ $entry->provider_reference }}</div>
                            @endif
                        </details></td>
                        @if ($canConfirm || $canApprove)
                            <td>
                                @if ($entry->credit_id === null && $entry->cancelled_at === null)
                                    @if ($canConfirm)
                                        <form method="post" action="{{ route('customers.orders.returns.pos.confirm', [...$args, $entry->id]) }}" class="mb-2">
                                            @csrf
                                            <label class="d-block form-label">Sağlayıcı teyit tarihi
                                                <input class="form-control form-control-sm" name="confirmed_on" maxlength="10" placeholder="GG.AA.YYYY" value="{{ old('confirmed_on', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                                            </label>
                                            <label class="d-block form-label">Sağlayıcı iade referansı
                                                <input class="form-control form-control-sm" name="provider_reference" maxlength="64" required>
                                            </label>
                                            <button class="btn btn-sm btn-primary">Teyidi kaydet</button>
                                        </form>
                                    @endif
                                    @if ($canApprove)
                                        <details>
                                            <summary>Onayı iptal et</summary>
                                            <form method="post" action="{{ route('customers.orders.returns.pos.cancel', [...$args, $entry->id]) }}">
                                                @csrf
                                                <label class="d-block form-label">İptal gerekçesi
                                                    <input class="form-control form-control-sm" name="cancellation_reason" maxlength="500" required>
                                                </label>
                                                <button class="btn btn-sm btn-outline-secondary">İptali kaydet</button>
                                            </form>
                                        </details>
                                    @endif
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $canConfirm || $canApprove ? 6 : 5 }}">POS iade kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($history->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $history->previousPageUrl() }}">Önceki</a>@endif
    @if ($history->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $history->nextPageUrl() }}">Sonraki</a>@endif
@endsection
