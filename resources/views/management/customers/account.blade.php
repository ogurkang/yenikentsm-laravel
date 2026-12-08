@extends('management.layout')
@section('title', 'Müşteri cari hesabı')

@section('content')
    @php($money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)))
    <a href="{{ route('customers.index', $company) }}">Müşterilere dön</a>
    <h1 class="h3 my-3">{{ $name }} · Cari hesap</h1>
    @if ($hasOpening) <p><a href="{{ route('customers.openings.corrections', [$company, $customer]) }}">Açılış düzeltmeleri</a></p> @endif
    <dl class="row">
        <div class="col-md-4"><dt>Net cari bakiye</dt><dd>{{ $money($summary['balance']) }} TL</dd></div>
        <div class="col-md-4"><dt>Müşterinin açık borcu</dt><dd>{{ $money($summary['debt']) }} TL</dd></div>
        <div class="col-md-4"><dt>Müşterinin avansı / alacağı</dt><dd>{{ $money($summary['advance']) }} TL</dd></div>
        <div class="col-md-4"><dt>Mahsup edilebilir tahsilat avansı</dt><dd>{{ $money($availableAdvance) }} TL</dd></div>
    </dl>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @foreach (['opening', 'collection', 'pos', 'advance'] as $bag)
        @if ($errors->getBag($bag)->any())
            <ul class="alert alert-danger" role="alert">@foreach ($errors->getBag($bag)->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        @endif
    @endforeach
    @if ($canOpen)
        <details class="mb-3" @if ($errors->opening->any()) open @endif>
            <summary class="fw-semibold">Açılış bakiyesi kaydet</summary>
            <form class="row g-3 mt-1" method="post" action="{{ route('customers.openings.store', [$company, $customer]) }}">
                @csrf
                <input type="hidden" name="opening_operation" value="{{ old('opening_operation', $openingOperation) }}">
                <label class="col-md-3 form-label">Bakiye yönü
                    <select class="form-select" name="opening_side">
                        <option value="debt">Müşterinin borcu</option>
                        <option value="credit" @selected(old('opening_side') === 'credit')>Müşterinin alacağı</option>
                    </select>
                </label>
                <label class="col-md-3 form-label">Açılış tarihi
                    <input class="form-control" name="opening_date" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" value="{{ old('opening_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                </label>
                <label class="col-md-3 form-label">Tutar (TL)
                    <input class="form-control" name="opening_amount" inputmode="decimal" maxlength="13" value="{{ old('opening_amount') }}" required>
                </label>
                <label class="col-md-3 form-label">Gerekçe
                    <input class="form-control" name="opening_reason" maxlength="500" value="{{ old('opening_reason') }}" required>
                </label>
                <div class="col-12"><button class="btn btn-primary">Açılışı kaydet</button></div>
            </form>
        </details>
    @endif
    @if ($canCollect && $funds->isNotEmpty())
        <details class="mb-4" @if ($errors->collection->any() || $selectedOrder > 0) open @endif>
            <summary class="fw-semibold">Tahsilat kaydet</summary>
            <form class="row g-3 mt-1" method="post" action="{{ route('customers.collections.store', [$company, $customer]) }}">
                @csrf
                <input type="hidden" name="collection_operation" value="{{ old('collection_operation', $collectionOperation) }}">
                <label class="col-md-3 form-label">Kasa veya banka hesabı
                    <select class="form-select" name="account_id" required>
                        <option value="">Hesap seçin</option>
                        @foreach ($funds as $fund)
                            <option value="{{ $fund->id }}" @selected((string) old('account_id') === (string) $fund->id)>{{ $fund->name }} · {{ $fund->method === 'cash' ? 'Kasa' : 'Banka' }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="col-md-3 form-label">Tahsilat tarihi
                    <input class="form-control" name="collection_date" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" value="{{ old('collection_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                </label>
                <label class="col-md-3 form-label">Ödeme tutarı (TL)
                    <input class="form-control" name="amount" inputmode="decimal" maxlength="13" value="{{ old('amount') }}" required>
                </label>
                <label class="col-md-3 form-label">Belge referansı (isteğe bağlı)
                    <input class="form-control" name="reference" maxlength="100" value="{{ old('reference') }}">
                </label>
                @if ($funds->count() > 1)
                    <div class="col-12">
                        <details @if (collect(old('payments', []))->contains(fn ($line) => is_array($line) && (filled($line['account_id'] ?? null) || filled($line['amount'] ?? null))) || $errors->collection->has('payments')) open @endif>
                            <summary>Ödemeyi birden fazla hesaba böl</summary>
                            <div class="mt-2">
                                @for ($index = 0; $index < min(4, $funds->count() - 1); $index++)
                                    <div class="row g-2">
                                        <label class="col-md-5 form-label">Ek ödeme hesabı <span class="visually-hidden">{{ $index + 1 }}</span>
                                            <select class="form-select" name="payments[{{ $index }}][account_id]">
                                                <option value="">Hesap seçin</option>
                                                @foreach ($funds as $fund)
                                                    <option value="{{ $fund->id }}" @selected((string) old("payments.$index.account_id") === (string) $fund->id)>{{ $fund->name }} · {{ $fund->method === 'cash' ? 'Kasa' : 'Banka' }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="col-md-3 form-label">Ek ödeme tutarı (TL) <span class="visually-hidden">{{ $index + 1 }}</span>
                                            <input class="form-control" name="payments[{{ $index }}][amount]" inputmode="decimal" maxlength="13" value="{{ old("payments.$index.amount") }}">
                                        </label>
                                    </div>
                                @endfor
                            </div>
                        </details>
                    </div>
                @endif
                @if ($canSelectOrder)
                    <label class="col-md-4 form-label">Sipariş Sıra No (isteğe bağlı)
                        <input class="form-control" name="order_id" type="number" min="1" value="{{ old('order_id', $selectedOrder ?: '') }}">
                        <span class="form-text">Boş bırakırsanız tahsilat en eski açık satıştan başlayarak uygulanır.</span>
                    </label>
                @endif
                <div class="col-12"><button class="btn btn-primary">Tahsilatı kaydet</button></div>
            </form>
        </details>
    @elseif ($canCollect)
        <p>Tahsilat kaydetmek için bir kasa veya banka hesabı tanımlanmalı.</p>
    @endif
    @if ($canCollectPos)
        <details class="mb-4" @if ($errors->pos->any()) open @endif>
            <summary class="fw-semibold">POS tahsilatı kaydet</summary>
            <form class="row g-3 mt-1" method="post" action="{{ route('customers.pos.store', [$company, $customer]) }}">
                @csrf
                <input type="hidden" name="pos_operation" value="{{ old('pos_operation', (string) \Illuminate\Support\Str::uuid()) }}">
                <label class="col-md-3 form-label">Kart tahsilatı (TL)
                    <input class="form-control" name="pos_amount" inputmode="decimal" maxlength="13" value="{{ old('pos_amount') }}" required>
                </label>
                <label class="col-md-3 form-label">Tahsilat tarihi
                    <input class="form-control" name="pos_date" type="text" maxlength="10" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" value="{{ old('pos_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                </label>
                <label class="col-md-3 form-label">Terminal numarası veya kodu
                    <input class="form-control" name="pos_terminal" maxlength="32" value="{{ old('pos_terminal') }}" required>
                </label>
                <label class="col-md-3 form-label">POS işlem referansı
                    <input class="form-control" name="pos_reference" maxlength="64" value="{{ old('pos_reference') }}" required>
                </label>
                @if ($canSelectOrder)
                    <label class="col-md-4 form-label">Sipariş Sıra No (isteğe bağlı)
                        <input class="form-control" name="pos_order_id" type="number" min="1" value="{{ old('pos_order_id', $selectedOrder ?: '') }}">
                    </label>
                @endif
                <div class="col-12"><button class="btn btn-primary">POS tahsilatını kaydet</button></div>
            </form>
        </details>
    @endif
    @if ($canApplyAdvance)
        <details class="mb-4" @if ($errors->advance->any()) open @endif>
            <summary class="fw-semibold">Avansı satışa mahsup et</summary>
            <form class="row g-3 mt-1" method="post" action="{{ route('customers.advances.apply', [$company, $customer]) }}">
                @csrf
                <input type="hidden" name="advance_operation" value="{{ old('advance_operation', (string) \Illuminate\Support\Str::uuid()) }}">
                <label class="col-md-3 form-label">Mahsup tutarı (TL)
                    <input class="form-control" name="advance_amount" inputmode="decimal" maxlength="13" value="{{ old('advance_amount') }}" required>
                </label>
                <label class="col-md-3 form-label">Mahsup tarihi
                    <input class="form-control" name="advance_date" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" value="{{ old('advance_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                </label>
                @if ($canSelectAdvanceOrder)
                    <label class="col-md-4 form-label">Sipariş Sıra No (isteğe bağlı)
                        <input class="form-control" name="advance_order_id" type="number" min="1" value="{{ old('advance_order_id') }}">
                        <span class="form-text">Boş bırakırsanız mahsup en eski açık satıştan başlar.</span>
                    </label>
                @endif
                <div class="col-12"><button class="btn btn-primary">Mahsubu kaydet</button></div>
            </form>
        </details>
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">İşlem</th><th scope="col">Hesap</th><th scope="col">Tutar (TL)</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($entry->effective_date)->format('d.m.Y') }}</td>
                        <td>{{ match ($entry->kind) { 'collection' => 'Tahsilat', 'pos_refund' => 'POS iadesi', 'product_return_credit' => 'Ürün iadesi bedeli', 'product_return_payout' => 'Müşteriye ürün iadesi ödemesi', 'advance_application' => 'Tahsilat avansı mahsubu', 'sale' => 'Teslimat satışı', 'order_deposit' => 'Sipariş depozito mahsubu', 'opening_correction' => 'Açılış düzeltmesi', default => $entry->signed_cents > 0 ? 'Açılış borcu' : 'Açılış alacağı' } }}</td>
                        <td>{{ $entry->kind === 'collection' && $collectionPayments->has($entry->id) ? 'Birden fazla hesap' : ($entry->fund_name ?? '–') }}</td>
                        <td>{{ $entry->kind === 'advance_application' ? '–' : (($entry->signed_cents > 0 ? '+' : '').$money($entry->signed_cents)) }}</td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                            <div>{{ $entry->actor_name }} · {{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                            @if ($entry->reference !== null) <div>@if (in_array($entry->kind, ['sale', 'order_deposit'], true))Sipariş @endif{{ $entry->reference }}</div> @endif
                            @if ($entry->kind === 'collection')
                                @foreach ($collectionPayments->get($entry->id, []) as $payment)
                                    <div>{{ $payment->name }} · {{ $payment->method === 'cash' ? 'Kasa' : 'Banka' }} · {{ $money($payment->amount_cents) }} TL</div>
                                @endforeach
                                @php($allocations = $collectionAllocations->get($entry->id, collect()))
                                @foreach ($allocations as $allocation)
                                    <div>Sipariş {{ $allocation->order_id }} · Teslimat {{ $allocation->delivery_id }} · {{ $money($allocation->amount_cents) }} TL @if ($allocation->from_advance) · Avans mahsubu @endif</div>
                                @endforeach
                                @php($unallocated = -(int) $entry->signed_cents - $allocations->sum('amount_cents'))
                                @if ($refundedCollections->has($entry->id))<div>Tahsilat iade edildi.</div>@elseif ($unallocated > 0)<div>Siparişe ayrılmamış tutar · {{ $money($unallocated) }} TL</div>@endif
                            @endif
                            @if ($entry->kind === 'advance_application')
                                @foreach ($advanceHistory->get($entry->id, []) as $allocation)
                                    <div>Tahsilat {{ $allocation->customer_collection_id }} · Sipariş {{ $allocation->order_id }} · Teslimat {{ $allocation->delivery_id }} · {{ $money($allocation->amount_cents) }} TL</div>
                                @endforeach
                            @endif
                        </details></td>
                    </tr>
                @empty
                    <tr><td colspan="6">Cari hareket yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a> @endif
    @if ($entries->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a> @endif
@endsection
