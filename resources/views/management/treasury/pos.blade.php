@extends('management.layout')
@section('title', 'POS tahsilatları')

@section('content')
    @php($money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)).' TL')
    <a href="{{ route('treasury.index', $company) }}">Kasa ve bankaya dön</a>
    <h1 class="h3 my-3">POS tahsilatları</h1>
    <p>Bankaya geçmesi beklenen brüt tutar <strong>{{ $money($pendingCents) }}</strong></p>
    <a class="btn btn-outline-secondary mb-3" href="{{ route('treasury.pos.index', [$company, 'bekleyen' => $pendingOnly ? null : 1]) }}">{{ $pendingOnly ? 'Tüm kayıtları göster' : 'Yalnızca bekleyenleri göster' }}</a>
    @if (session('status'))<p class="alert alert-success" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canSettle && $banks->isEmpty())<p>Banka geçişi kaydetmek için bir banka hesabı tanımlayın.</p>@endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Tahsilat tarihi</th><th scope="col">Müşteri</th><th scope="col">Brüt tutar</th><th scope="col">Durum</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($entry->collection_date)->format('d.m.Y') }}</td>
                        <td>{{ $entry->customer_name }}</td>
                        <td>{{ $money($entry->amount_cents) }}</td>
                        <td>{{ match (true) {
                            $entry->refunded_on !== null || (int) $entry->remaining_cents === 0 => 'İade edildi',
                            $entry->settled_on !== null => 'Bankaya geçti',
                            default => 'Bankaya geçiş bekliyor',
                        } }}</td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                            <div>{{ $entry->terminal }} · {{ $entry->transaction_reference }}</div>
                            <div>{{ $entry->actor_name }} · {{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                            @if ($entry->pre_settlement_refund_cents > 0)
                                <div>Geçiş öncesi iade {{ $money($entry->pre_settlement_refund_cents) }}</div>
                                @if (!$entry->settled_on && $entry->remaining_cents > 0)
                                    <div>Geçiş bekleyen brüt tutar {{ $money($entry->remaining_cents) }}</div>
                                @endif
                            @endif
                            @if ($entry->settled_on)
                                <div>{{ $entry->bank_name }} · {{ \Illuminate\Support\Carbon::parse($entry->settled_on)->format('d.m.Y') }}</div>
                                <div>Komisyon {{ $money($entry->commission_cents) }} · Bankaya geçen {{ $money($entry->net_cents) }}</div>
                                <div>{{ $entry->settler_name }} · {{ \Illuminate\Support\Carbon::parse($entry->settled_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @if ($entry->settlement_reference)<div>{{ $entry->settlement_reference }}</div>@endif
                            @endif
                        </details><a href="{{ route('treasury.pos.refunds.index', [$company, $entry->id]) }}">İadeler</a></td>
                    </tr>
                    @if (!$entry->refunded_on && !$entry->settled_on && $entry->remaining_cents > 0 && $canSettle && $banks->isNotEmpty())
                        @php($retry = (string) old('receipt') === (string) $entry->id)
                        <tr><td colspan="6">
                            <details @if ($retry && $errors->any()) open @endif>
                                <summary>Banka geçişini kaydet</summary>
                                <form action="{{ route('treasury.pos.settle', [$company, $entry->id]) }}" method="post" class="row g-2 mt-1">
                                    @csrf
                                    <input type="hidden" name="receipt" value="{{ $entry->id }}">
                                    <label class="col-md-3 form-label">Banka hesabı
                                        <select class="form-select" name="bank_account_id" required>
                                            <option value="">Hesap seçin</option>
                                            @foreach ($banks as $bank)<option value="{{ $bank->id }}" @selected($retry && old('bank_account_id') == $bank->id)>{{ $bank->name }}</option>@endforeach
                                        </select>
                                    </label>
                                    <label class="col-md-3 form-label">Geçiş tarihi
                                        <input class="form-control" name="settled_on" type="text" maxlength="10" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" value="{{ $retry ? old('settled_on') : now('Europe/Istanbul')->format('d.m.Y') }}" required>
                                    </label>
                                    <label class="col-md-3 form-label">Komisyon (TL)
                                        <input class="form-control" name="commission" maxlength="13" inputmode="decimal" value="{{ $retry ? old('commission') : '0' }}" required>
                                    </label>
                                    <label class="col-md-3 form-label">Banka referansı
                                        <input class="form-control" name="reference" maxlength="100" value="{{ $retry ? old('reference') : '' }}">
                                    </label>
                                    <div class="col-12"><button class="btn btn-primary">Geçişi kaydet</button></div>
                                </form>
                            </details>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="6">POS kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a>@endif
    @if ($entries->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a>@endif
@endsection
