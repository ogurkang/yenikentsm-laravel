@extends('management.layout')
@section('title', 'Hesap hareketleri')

@section('content')
    <a href="{{ route('treasury.index', $company) }}">Kasa ve bankaya dön</a>
    <h1 class="h3 my-3">{{ $fund->name }} · Hesap hareketleri</h1>
    <p><a href="{{ route('treasury.corrections.index', [$company, $fund->id]) }}">Açılış düzeltmeleri</a></p>
    @if ($fund->method === 'cash')
        <p><a href="{{ route('treasury.cash_counts.index', [$company, $fund->id]) }}">Kasa sayımları</a></p>
    @endif
    <p class="fs-5">Kayıtlı bakiye <strong>{{ str_replace('.', ',', (string) \Brick\Math\BigDecimal::of($balance)->multipliedBy('0.01')->toScale(2)) }} TL</strong></p>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif
    @if ($canRecord || $canOpen)
        <details class="mb-4" @if ($errors->any()) open @endif>
            <summary>Hareket ekle</summary>
            <form method="post" class="row g-3 mt-1" action="{{ route('treasury.movements.store', [$company, $fund->id]) }}">
                @csrf
                <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
                <label class="col-md-3 form-label">İşlem türü
                    <select class="form-select" name="kind" required>
                        @if ($canOpen) <option value="opening" @selected(old('kind') === 'opening')>Açılış bakiyesi</option> @endif
                        @if ($canRecord)
                            <option value="in" @selected(old('kind', 'in') === 'in')>Para girişi</option>
                            <option value="out" @selected(old('kind') === 'out')>Para çıkışı</option>
                            <option value="transfer" @selected(old('kind') === 'transfer')>Virman</option>
                        @endif
                    </select>
                </label>
                <label class="col-md-3 form-label">Tutar (TL)
                    <input class="form-control" name="amount" inputmode="decimal" maxlength="14" value="{{ old('amount') }}" required>
                </label>
                <label class="col-md-3 form-label">İşlem tarihi
                    <input class="form-control" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" name="movement_date" value="{{ old('movement_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                </label>
                @if ($canRecord)
                    <label class="col-md-3 form-label">Hedef hesap (virman için)
                        <select class="form-select" name="destination_id">
                            <option value="">Hesap seçin</option>
                            @foreach ($accountNames->except($fund->id) as $id => $name)
                                <option value="{{ $id }}" @selected((string) old('destination_id') === (string) $id)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <label class="col-12 form-label">Açıklama
                    <input class="form-control" name="note" maxlength="500" value="{{ old('note') }}" required>
                </label>
                <div class="col-12"><button class="btn btn-primary">Hareketi kaydet</button></div>
            </form>
        </details>
    @endif

    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">İşlem</th><th scope="col">Açıklama</th><th scope="col">Tutar (TL)</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($entry->movement_date)->format('d.m.Y') }}</td>
                        <td>{{ match ($entry->kind) { 'opening' => 'Açılış bakiyesi', 'opening_correction' => 'Açılış düzeltmesi', 'in' => 'Para girişi', 'out' => 'Para çıkışı', 'transfer' => 'Virman', 'supplier_payment' => 'Tedarikçi ödemesi', 'cash_difference' => 'Kasa sayım farkı', 'expense_payment' => 'Gider ödemesi', 'pos_refund' => 'POS iadesi', 'product_return_payout' => 'Ürün iadesi ödemesi', 'pos_settlement' => 'POS banka geçişi', 'customer_collection' => 'Müşteri tahsilatı' } }}</td>
                        <td>{{ $entry->note }}
                            @if ($entry->counterparty_id)
                                <div><a href="{{ route('treasury.statement', [$company, $entry->counterparty_id]) }}">{{ $accountNames[$entry->counterparty_id] }}</a></div>
                            @endif
                        </td>
                        <td>{{ $entry->signed_cents > 0 ? '+' : '' }}{{ str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $entry->signed_cents)->multipliedBy('0.01')->toScale(2)) }}</td>
                        <td>
                            <details>
                                <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                                <div>{{ $entry->actor_name }} · {{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">Henüz hesap hareketi yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a> @endif
    @if ($entries->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a> @endif
@endsection
