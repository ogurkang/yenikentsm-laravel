@extends('management.layout')
@section('title', 'Tedarikçi cari hesabı')

@section('content')
    <a href="{{ route('suppliers.index', $company) }}">Tedarikçilere dön</a>
    <h1 class="h3 my-3">{{ $name }} · Cari hesap</h1>
    @if ($hasOpening) <p><a href="{{ route('suppliers.openings.corrections', [$company, $supplier]) }}">Açılış düzeltmeleri</a></p> @endif
    <dl class="row mb-3">
        <div class="col-md-4"><dt>Net cari bakiye</dt><dd>{{ str_replace('.', ',', (string) $summary['balance']) }} TL</dd></div>
        <div class="col-md-4"><dt>Açık borç tutarı</dt><dd>{{ str_replace('.', ',', (string) $summary['open']) }} TL</dd></div>
        <div class="col-md-4"><dt>Mahsup edilmemiş avans / alacak</dt><dd>{{ str_replace('.', ',', (string) $summary['advance']) }} TL</dd></div>
    </dl>
    @if ($summary['opening_due']->isPositive())
        <p>Kalan açılış borcu {{ str_replace('.', ',', (string) $summary['opening_due']) }} TL</p>
    @endif
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif
    @if ($errors->opening->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->opening->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canOpen)
        <details class="mb-4" @if ($errors->opening->any()) open @endif>
            <summary class="fw-semibold">Açılış bakiyesi kaydet</summary>
            <form method="post" action="{{ route('suppliers.openings.store', [$company, $supplier]) }}" class="row g-3 mt-1">
                @csrf
                <input type="hidden" name="opening_operation" value="{{ old('opening_operation', $openingOperation) }}">
                <label class="col-md-3 form-label">Bakiye yönü
                    <select class="form-select" name="opening_side">
                        <option value="debt">Tedarikçiye borcumuz</option>
                        <option value="credit" @selected(old('opening_side') === 'credit')>Tedarikçiden alacağımız</option>
                    </select>
                </label>
                <label class="col-md-3 form-label">Açılış tarihi
                    <input class="form-control" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" name="opening_date" value="{{ old('opening_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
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
    @if ($canRecordPayment || $canApplyAdvance)
        <datalist id="payment-open-documents">
            @foreach ($summary['documents'] as $document)
                <option value="{{ $document->id }}">{{ $document->number }} · {{ str_replace('.', ',', (string) $document->open) }} TL</option>
            @endforeach
        </datalist>
    @endif
    @if ($canRecordPayment)
        <details class="mb-4" @if ($errors->any()) open @endif>
            <summary class="fw-semibold">Ödeme kaydet</summary>
            <form method="post" action="{{ route('suppliers.payments.store', [$company, $supplier]) }}" class="row g-3 mt-1">
                @csrf
                <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
                <label class="col-md-3 form-label">Tutar (TL)
                    <input class="form-control" name="amount" inputmode="decimal" maxlength="13" value="{{ old('amount') }}" required>
                </label>
                <label class="col-md-3 form-label">Ödeme tarihi
                    <input class="form-control" name="payment_date" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" value="{{ old('payment_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                </label>
                <label class="col-md-3 form-label">Ödeme yöntemi
                    <select class="form-select" name="method" required>
                        <option value="cash" @selected(old('method') === 'cash')>Nakit</option>
                        <option value="bank" @selected(old('method') === 'bank')>Banka</option>
                    </select>
                </label>
                <label class="col-md-3 form-label">Dekont veya referans (isteğe bağlı)
                    <input class="form-control" name="reference" maxlength="100" value="{{ old('reference') }}">
                </label>
                <div class="col-md-6">
                    <label class="form-label" for="payment-purchase">Alım belgesi Sıra No (isteğe bağlı)</label>
                    <input class="form-control" id="payment-purchase" name="purchase_id" type="number" min="1" list="payment-open-documents" value="{{ old('purchase_id') }}" aria-describedby="payment-allocation-help">
                    <div id="payment-allocation-help" class="form-text">Boş bırakılırsa önce açık açılış borcuna, ardından en eski belgelere uygulanır. Artan tutar avans olarak kalır.</div>
                </div>
                @if ($treasuryAccounts->isNotEmpty())
                    <label class="col-md-6 form-label">Kasa veya banka hesabı
                        <select class="form-select" name="treasury_account_id">
                            <option value="">Daha sonra eşleştir</option>
                            @foreach ($treasuryAccounts as $fund)
                                <option value="{{ $fund->id }}" @selected((string) old('treasury_account_id') === (string) $fund->id)>
                                    {{ $fund->method === 'cash' ? 'Nakit' : 'Banka' }} · {{ $fund->name }}
                                </option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <div class="col-12"><button class="btn btn-primary" type="submit">Ödemeyi kaydet</button></div>
            </form>
        </details>
    @endif
    @if ($canApplyAdvance && (($summary['advance']->isPositive() && $summary['open']->isPositive()) || $errors->advance->any()))
        <details class="mb-4" @if ($errors->advance->any()) open @endif>
            <summary class="fw-semibold">Avansı mahsup et</summary>
            @if ($errors->advance->any())
                <ul class="alert alert-danger mt-2" role="alert">
                    @foreach ($errors->advance->all() as $message) <li>{{ $message }}</li> @endforeach
                </ul>
            @endif
            <form method="post" action="{{ route('suppliers.advances.apply', [$company, $supplier]) }}" class="row g-3 mt-1">
                @csrf
                <input type="hidden" name="advance_operation" value="{{ old('advance_operation', $advanceOperation) }}">
                <label class="col-md-3 form-label">Mahsup tutarı (TL)
                    <input class="form-control" name="advance_amount" inputmode="decimal" maxlength="13" value="{{ old('advance_amount') }}" required>
                </label>
                <div class="col-md-4">
                    <label class="form-label" for="advance-purchase">Alım belgesi Sıra No (isteğe bağlı)</label>
                    <input class="form-control" id="advance-purchase" name="advance_purchase_id" type="number" min="1" list="payment-open-documents" value="{{ old('advance_purchase_id') }}" aria-describedby="advance-allocation-help">
                    <div id="advance-allocation-help" class="form-text">Boş bırakılırsa önce açık açılış borcuna, ardından en eski belgelere uygulanır.</div>
                </div>
                <label class="col-md-5 form-label">Not (isteğe bağlı)
                    <input class="form-control" name="advance_note" maxlength="500" value="{{ old('advance_note') }}">
                </label>
                <div class="col-12"><button class="btn btn-primary" type="submit">Mahsubu kaydet</button></div>
            </form>
        </details>
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">İşlem</th><th scope="col">Belge</th><th scope="col">Tarih</th><th scope="col">Vade</th><th scope="col">Tutar (TL)</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        <td>{{ match ($entry->kind) { 'purchase' => 'Alım', 'return' => 'Onaylı iade', 'payment' => 'Ödeme', 'advance' => 'Avans mahsubu', 'opening' => $entry->amount->isPositive() ? 'Açılış borcu' : 'Açılış alacağı', 'opening_correction' => 'Açılış düzeltmesi' } }}</td>
                        <td>
                            @if ($canViewStock && $entry->purchase_id !== null)
                                @php($destination = $entry->kind === 'purchase' ? route('stock.purchases.show', [$company, $entry->warehouse_id, $entry->purchase_id]) : route('stock.supplier_returns.index', ['company' => $company, 'warehouse' => $entry->warehouse_id, 'purchase' => $entry->purchase_id, 'iade' => $entry->id]))
                                <a href="{{ $destination }}">{{ $entry->document_number }}</a>
                            @else
                                {{ $entry->document_number }}
                            @endif
                        </td>
                        <td>{{ $entry->effective_date ? \Illuminate\Support\Carbon::parse($entry->effective_date)->format('d.m.Y') : \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y') }}</td>
                        <td>{{ $entry->due_date ? \Illuminate\Support\Carbon::parse($entry->due_date)->format('d.m.Y') : '—' }}</td>
                        <td>{{ match ($entry->kind) { 'purchase' => '+', 'opening_correction' => $entry->amount->isPositive() ? '+' : '', 'advance', 'opening' => '', default => '−' } }}{{ str_replace('.', ',', (string) $entry->amount) }}</td>
                        <td>
                            <details>
                                <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                                <div>{{ $entry->actor_name }} · {{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @if ($entry->kind === 'payment')
                                    <div>{{ $entry->payment_method === 'cash' ? 'Nakit' : 'Banka' }}</div>
                                @endif
                                @if (isset($entry->allocations))
                                    @foreach ($entry->allocations as $allocation)
                                        <div>{{ $allocation->document_number }} · Mahsup {{ str_replace('.', ',', (string) $allocation->amount) }} TL</div>
                                    @endforeach
                                @endif
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7">Cari hareket yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a> @endif
    @if ($entries->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a> @endif
@endsection
