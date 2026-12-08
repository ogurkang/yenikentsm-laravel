@extends('management.layout')
@section('title', 'Kasa ve banka')

@section('content')
    <a href="{{ route('management.dashboard', $company) }}">Yönetim ekranına dön</a>
    <h1 class="h3 my-3">Kasa ve banka</h1>
    <p><a href="{{ route('treasury.periods.index', $company) }}">Dönem kapanışları</a></p>
    <p><a href="{{ route('treasury.pos.index', $company) }}">POS tahsilatları</a></p>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif
    @if ($canCreate)
        <details class="mb-4" @if ($errors->has('name')) open @endif>
            <summary class="fw-semibold">Hesap ekle</summary>
            <form method="post" action="{{ route('treasury.accounts.store', $company) }}" class="row g-3 mt-1">
                @csrf
                <label class="col-md-3 form-label">Hesap türü
                    <select class="form-select" name="method" required>
                        <option value="cash" @selected(old('method') === 'cash')>Merkez kasa</option>
                        <option value="bank" @selected(old('method') === 'bank')>Banka</option>
                    </select>
                </label>
                <label class="col-md-5 form-label">Hesap adı
                    <input class="form-control" name="name" maxlength="120" value="{{ old('name') }}" required>
                </label>
                <div class="col-12"><button class="btn btn-primary">Hesabı kaydet</button></div>
            </form>
        </details>
    @endif
    @if ($accountOptions->isNotEmpty())
        <h2 class="h5">Hesaplar</h2>
        <ul class="mb-4">
            @foreach ($accountOptions as $fund)
                <li><a href="{{ route('treasury.statement', [$company, $fund->id]) }}">{{ $fund->name }} hesabı</a></li>
            @endforeach
        </ul>
    @endif
    <h2 class="h5">Tedarikçi ödeme çıkışları</h2>
    <form class="d-flex flex-wrap align-items-end gap-2 mb-3" method="get" action="{{ route('treasury.index', $company) }}">
        <label class="form-label mb-0">Hesaba göre filtrele
            <select class="form-select" name="hesap">
                <option value="">Tümü</option>
                @foreach ($accountOptions as $fund)
                    <option value="{{ $fund->id }}" @selected($selected === (int) $fund->id && ! $unassigned)>{{ $fund->name }}</option>
                @endforeach
            </select>
        </label>
        <button class="btn btn-outline-secondary">Filtrele</button>
        <a class="btn btn-outline-secondary" href="{{ route('treasury.index', ['company' => $company, 'eslesmemis' => 1]) }}">Eşleşmemiş ödemeler</a>
    </form>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">Tedarikçi</th><th scope="col">Çıkış (TL)</th><th scope="col">Hesap</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($payments as $payment)
                    <tr>
                        <td>{{ $payment->id }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($payment->payment_date)->format('d.m.Y') }}</td>
                        <td>{{ $payment->supplier_name }}</td>
                        <td>{{ str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $payment->amount_cents)->multipliedBy('0.01')->toScale(2)) }}</td>
                        <td>
                            {{ $payment->account_name ?? 'Eşleşmemiş' }}
                            @if ($canLink && $payment->account_name === null)
                                <form method="post" class="mt-2" action="{{ route('treasury.payments.link', [$company, $payment->id]) }}">
                                    @csrf
                                    <label class="form-label">Ödeme hesabı
                                        <select class="form-select form-select-sm" name="treasury_account_id" required>
                                            <option value="">Hesap seçin</option>
                                            @foreach ($accountOptions->where('method', $payment->method) as $fund)
                                                <option value="{{ $fund->id }}">{{ $fund->name }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <button class="btn btn-sm btn-outline-primary">Eşleştir</button>
                                </form>
                            @endif
                        </td>
                        <td>
                            <details>
                                <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                                <div>{{ $payment->actor_name }} · {{ $payment->method === 'cash' ? 'Nakit' : 'Banka' }}</div>
                                @if ($payment->reference) <div>{{ $payment->reference }}</div> @endif
                                @if ($payment->linked_at)
                                    <div>{{ $payment->linked_by }} · {{ \Illuminate\Support\Carbon::parse($payment->linked_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @endif
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">Bu filtreye uygun ödeme kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($payments->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $payments->previousPageUrl() }}">Önceki</a> @endif
    @if ($payments->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $payments->nextPageUrl() }}">Sonraki</a> @endif
@endsection
