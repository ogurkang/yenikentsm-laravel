@extends('management.layout')
@section('title', 'Ürün iadeleri')
@section('content')
    @php($time = static fn ($value) => \Illuminate\Support\Carbon::parse($value, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i'))
    @php($money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)).' TL')
    <a href="{{ route('customers.orders.show', [$company, $customer, $order]) }}">Siparişe dön</a>
    <h1 class="h3 my-3">Ürün iadeleri · Sipariş {{ $order }}</h1>
    @if (session('status'))<p class="alert alert-success" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canRequest)
        @if ($lines->isNotEmpty())
            <h2 class="h5">Fiziksel iade talebi</h2>
            <p>Onaylanan sağlam ürünler çıkış deposunun satış stoğuna alınır. Hasarlı ve fire ürünlerin durumu iade geçmişine kaydedilir.</p>
            <form class="row g-2 mb-3" method="post" action="{{ route('customers.orders.returns.store', [$company, $customer, $order]) }}">
                @csrf
                <input type="hidden" name="operation" value="{{ old('operation', (string) \Illuminate\Support\Str::uuid()) }}">
                <label class="col-md-6 form-label">Teslimat ve ürün
                    <select class="form-select" name="delivery_line" required>
                        <option value="">Seçin</option>
                        @foreach ($lines as $line)
                            <option value="{{ $line->line_id }}" @selected(old('delivery_line') == $line->line_id)>
                                Teslimat {{ $line->delivery_id }} · {{ \Illuminate\Support\Carbon::parse($line->delivered_on)->format('d.m.Y') }} · {{ $line->warehouse_name }} · {{ $line->product_name }} · {{ $line->remaining }} adet
                            </option>
                        @endforeach
                    </select>
                </label>
                <label class="col-md-2 form-label">İade adedi
                    <input class="form-control" type="number" name="quantity" min="1" max="10000" value="{{ old('quantity') }}" required>
                </label>
                <label class="col-md-3 form-label">Ürünün durumu
                    <select class="form-select" name="condition" required>
                        <option value="">Seçin</option>
                        @foreach ($conditions as $value => $label)<option value="{{ $value }}" @selected(old('condition') === $value)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label class="col-md-6 form-label">İade gerekçesi
                    <input class="form-control" name="reason" maxlength="500" value="{{ old('reason') }}" required>
                </label>
                <div class="col-12"><button class="btn btn-primary">İade talebini kaydet</button></div>
            </form>
        @else
            <p>İade istenebilecek teslimat kalemi yok.</p>
        @endif
        @if ($lines->previousPageUrl())<a class="btn btn-outline-secondary mb-3" href="{{ $lines->previousPageUrl() }}">Önceki teslimat kalemleri</a>@endif
        @if ($lines->nextPageUrl())<a class="btn btn-outline-secondary mb-3" href="{{ $lines->nextPageUrl() }}">Sonraki teslimat kalemleri</a>@endif
    @endif
    <h2 class="h5">İade geçmişi</h2>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Teslimat</th><th scope="col">Ürün</th><th scope="col">Adet</th><th scope="col">Ürün durumu</th><th scope="col">Karar</th><th scope="col">Geçmiş</th>@if ($canDecide || $canCredit)<th scope="col">İşlem</th>@endif</tr></thead>
            <tbody>
                @forelse ($history as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td><td>{{ $entry->delivery_id }}</td><td>{{ $entry->product_name }}</td><td>{{ $entry->quantity }}</td>
                        <td>{{ $conditions[$entry->condition] }}</td>
                        <td>{{ match ($entry->decision) {
                            'approved' => $entry->condition === 'intact' ? 'Onaylandı, stoğa alındı' : 'Onaylandı, satış stoğu dışında',
                            'rejected' => 'Reddedildi',
                            default => 'Yönetici onayı bekliyor',
                        } }}
                            @if ($credit = $credits->get($entry->id))
                                @if ($credit->amount_cents > $credit->payout_cents + $credit->offset_cents)
                                    <div>{{ $money($credit->amount_cents - $credit->payout_cents - $credit->offset_cents) }} cari mahsup</div>
                                @endif
                                @if ($credit->payout_cents > 0)
                                    <div>{{ $money($credit->payout_cents) }} ödendi</div>
                                @endif
                                @if ($credit->offset_cents > 0)
                                    <div>{{ $money($credit->offset_cents) }} yeni sipariş mahsubu</div>
                                @endif
                            @endif
                        </td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                            <div>Talep · {{ $entry->requester_name }} · {{ $time($entry->requested_at) }} · {{ $entry->reason }}</div>
                            @if ($entry->decided_at)
                                <div>Karar · {{ $entry->reviewer_name }} · {{ $time($entry->decided_at) }}{{ $entry->decision_reason ? ' · '.$entry->decision_reason : '' }}</div>
                            @endif
                            @foreach ($movements->get($entry->id, []) as $movement)
                                <div>Stok hareketi {{ $movement->id }} · {{ $movement->quantity }} adet</div>
                            @endforeach
                            @if ($credit)
                                <div>Mali iade · {{ $credit->actor_name }} · {{ $time($credit->recorded_at) }} · {{ $money($credit->amount_cents) }} · {{ $credit->reason }}</div>
                                @if ($credit->payout_cents > 0)
                                    <div>Ödeme · {{ $credit->fund_name ?? 'POS' }} · {{ $money($credit->payout_cents) }} · {{ $credit->payout_reference }}</div>
                                @endif
                                @if ($credit->offset_order_id)
                                    <div>Yeni sipariş mahsubu · <a href="{{ route('customers.orders.show', [$company, $customer, $credit->offset_order_id]) }}">Sipariş {{ $credit->offset_order_id }}</a> · {{ $money($credit->offset_cents) }}</div>
                                @endif
                            @endif
                            @if ($entry->decision === 'approved')
                                <a href="{{ route('customers.orders.returns.pos.index', [$company, $customer, $order, $entry->id]) }}">POS iadesi</a>
                            @endif
                        </details></td>
                        @if ($canDecide || $canCredit)
                            <td>
                                @if ($canDecide && $entry->decision === null)
                                    <form method="post" action="{{ route('customers.orders.returns.decide', [$company, $customer, $order, $entry->id]) }}">
                                        @csrf
                                        <label class="form-label">Karar gerekçesi (ret için zorunlu)
                                            <input class="form-control form-control-sm" name="decision_reason" maxlength="500">
                                        </label>
                                        <button class="btn btn-sm btn-outline-primary" name="decision" value="approved">Onayla</button>
                                        <button class="btn btn-sm btn-outline-secondary" name="decision" value="rejected">Reddet</button>
                                    </form>
                                @elseif ($canCredit && ($quote = $quotes->get($entry->id)) && $quote['amount'] > 0)
                                    @if ($canOffset && $quote['payable'])
                                        <a class="btn btn-sm btn-outline-primary mb-2" href="{{ route('customers.orders.returns.offset.options', [$company, $customer, $order, $entry->id]) }}">Yeni siparişe mahsup et</a>
                                    @endif
                                    @if ($quote['payout'] === 0)
                                        <form method="post" action="{{ route('customers.orders.returns.credit', [$company, $customer, $order, $entry->id]) }}">
                                            @csrf
                                            <input type="hidden" name="expected_cents" value="{{ $quote['amount'] }}">
                                            <label class="form-label">Cari mahsup gerekçesi
                                                <input class="form-control form-control-sm" name="credit_reason" maxlength="500" required>
                                            </label>
                                            <button class="btn btn-sm btn-outline-primary">Borçtan {{ $money($quote['amount']) }} düş</button>
                                        </form>
                                    @elseif ($canPayout && $quote['payable'] && $funds->isNotEmpty())
                                        <form method="post" action="{{ route('customers.orders.returns.credit', [$company, $customer, $order, $entry->id]) }}">
                                            @csrf
                                            <input type="hidden" name="mode" value="payout">
                                            <input type="hidden" name="expected_cents" value="{{ $quote['amount'] }}">
                                            <input type="hidden" name="expected_payout" value="{{ $quote['payout'] }}">
                                            @if ($quote['amount'] > $quote['payout'])
                                                <div>Borçtan düşülecek {{ $money($quote['amount'] - $quote['payout']) }}</div>
                                            @endif
                                            <label class="form-label d-block">Ödemenin yapıldığı hesap
                                                <select class="form-select form-select-sm" name="payout_account" required>
                                                    <option value="">Seçin</option>
                                                    @foreach ($funds as $fund)
                                                        <option value="{{ $fund->id }}">{{ $fund->name }} · {{ $fund->method === 'cash' ? 'Kasa' : 'Banka' }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label class="form-label d-block">Fiş veya dekont numarası
                                                <input class="form-control form-control-sm" name="payout_reference" maxlength="120" required>
                                            </label>
                                            <label class="form-label d-block">İade gerekçesi
                                                <input class="form-control form-control-sm" name="credit_reason" maxlength="500" required>
                                            </label>
                                            <button class="btn btn-sm btn-outline-primary">{{ $money($quote['payout']) }} ödemeyi kaydet</button>
                                        </form>
                                    @else
                                        <span>Ödenmiş tutar için finans sorumlusuna başvurun.</span>
                                    @endif
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $canDecide || $canCredit ? 8 : 7 }}">İade talebi yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($history->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $history->previousPageUrl() }}">Önceki iadeler</a>@endif
    @if ($history->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $history->nextPageUrl() }}">Sonraki iadeler</a>@endif
@endsection
