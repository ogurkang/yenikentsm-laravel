@extends('management.layout')
@section('title', 'Gider')

@section('content')
    @php($remaining = $entry->amount_cents - $entry->paid_cents)
    <a href="{{ route('expenses.index', $company) }}">Giderlere dön</a>
    <h1 class="h3 my-3">{{ $entry->description }}</h1>
    <p>{{ $entry->category_name }} · {{ \Illuminate\Support\Carbon::parse($entry->expense_date)->format('d.m.Y') }}</p>
    <dl>
        @foreach (['Gider tutarı' => $entry->amount_cents, 'Ödenen' => $entry->paid_cents, 'Kalan borç' => $remaining] as $label => $cents)
            <dt>{{ $label }}</dt><dd>{{ str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)) }} TL</dd>
        @endforeach
    </dl>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canPay && $remaining > 0 && $accounts->isNotEmpty())
        <form method="post" enctype="multipart/form-data" action="{{ route('expenses.payments.store', [$company, $entry->id]) }}" class="row g-3 mb-4">
            @csrf
            <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
            <label class="col-md-3 form-label">Kasa veya banka hesabı
                <select class="form-select" name="account_id" required>
                    <option value="">Hesap seçin</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}" @selected((string) old('account_id') === (string) $account->id)>{{ $account->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="col-md-3 form-label">Ödeme tarihi
                <input class="form-control" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" name="payment_date" value="{{ old('payment_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
            </label>
            <label class="col-md-3 form-label">Ödeme tutarı (TL)
                <input class="form-control" name="amount" inputmode="decimal" maxlength="13" value="{{ old('amount') }}" required>
            </label>
            <label class="col-md-3 form-label">Belge referansı (isteğe bağlı)
                <input class="form-control" name="reference" maxlength="100" value="{{ old('reference') }}">
            </label>
            <label class="col-md-6 form-label">Ödeme belgesi (isteğe bağlı, PDF/JPEG/PNG, en çok 5 MB)
                <input class="form-control" type="file" name="document" accept=".pdf,.jpg,.jpeg,.png">
            </label>
            <div class="col-12"><button class="btn btn-primary">Ödemeyi kaydet</button></div>
        </form>
    @elseif ($canPay && $remaining > 0)
        <p>Ödeme kaydetmek için bir kasa veya banka hesabı tanımlanmalı.</p>
    @endif
    <section id="gider-gecmisi">
        <h2 class="h5">İşlem geçmişi</h2>
        <p>Kaydeden {{ $entry->actor_name }} · {{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</p>
        @if ($entry->document_id)
            <p><a href="{{ route('expenses.document', [$company, $entry->id]) }}">Gider belgesini indir</a></p>
        @endif
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">Hesap</th><th scope="col">Tutar (TL)</th><th scope="col">Geçmiş</th></tr></thead>
                <tbody>
                    @forelse ($payments as $payment)
                        <tr>
                            <td>{{ $payment->id }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($payment->payment_date)->format('d.m.Y') }}</td>
                            <td>{{ $payment->account_name }}</td>
                            <td>{{ str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $payment->amount_cents)->multipliedBy('0.01')->toScale(2)) }}</td>
                            <td><details>
                                <summary><span aria-hidden="true">&#128339;</span> Ödeme geçmişi</summary>
                                <div>{{ $payment->actor_name }} · {{ \Illuminate\Support\Carbon::parse($payment->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @if ($payment->reference) <div>{{ $payment->reference }}</div> @endif
                                @if ($payment->document_id)
                                    <div><a href="{{ route('expenses.payments.document', [$company, $entry->id, $payment->id]) }}">Ödeme belgesini indir</a></div>
                                @endif
                            </details></td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Ödeme kaydı yok.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($payments->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $payments->previousPageUrl() }}">Önceki</a> @endif
        @if ($payments->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $payments->nextPageUrl() }}">Sonraki</a> @endif
    </section>
@endsection
