@extends('management.layout')
@section('title', 'POS iadeleri')
@section('content')
    @php
        $money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2));
        $time = static fn ($value) => \Illuminate\Support\Carbon::parse($value, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i');
    @endphp
    <a href="{{ route('treasury.pos.index', $company) }}">POS tahsilatlarına dön</a>
    <h1 class="h3 my-3">POS iadeleri · {{ $entry->transaction_reference }}</h1>
    <p>{{ $entry->customer_name }} · {{ $entry->terminal }} · {{ $money($entry->amount_cents) }} TL</p>
    @if (session('status'))<p class="alert alert-success" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($hasProductRefund)
        <p>Bu tahsilat bir ürün iadesine bağlı. İşlemi ilgili siparişin ürün iade geçmişinden izleyin.</p>
    @endif
    @if ($canRequest)
        <form class="row g-2 mb-4" method="post" action="{{ route('treasury.pos.refunds.store', [$company, $receipt]) }}">
            @csrf
            <input type="hidden" name="operation" value="{{ old('operation', (string) \Illuminate\Support\Str::uuid()) }}">
            <label class="col-md-6 form-label">İade gerekçesi
                <input class="form-control" name="reason" maxlength="500" value="{{ old('reason') }}" required>
            </label>
            <div class="col-12"><button class="btn btn-primary">Tam iade talebi oluştur</button></div>
        </form>
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Durum</th><th scope="col">Geçmiş</th><th scope="col">İşlem</th></tr></thead>
            <tbody>
                @forelse ($entries as $refund)
                    <tr>
                        <td>{{ $refund->id }}</td>
                        <td>{{ match (true) {
                            $refund->confirmed_at !== null => 'İade edildi',
                            $refund->decision === 'approved' => 'Sağlayıcı teyidi bekliyor',
                            $refund->decision === 'rejected' => 'Reddedildi',
                            default => 'Yönetici onayı bekliyor',
                        } }}</td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                            <div>{{ $refund->requester_name }} · {{ $time($refund->requested_at) }} · {{ $refund->reason }}</div>
                            @if ($refund->decided_at)
                                <div>{{ $refund->reviewer_name }} · {{ $time($refund->decided_at) }}{{ $refund->decision_reason ? ' · '.$refund->decision_reason : '' }}</div>
                            @endif
                            @if ($refund->confirmed_at)
                                <div>{{ $refund->confirmer_name }} · {{ $time($refund->confirmed_at) }} · {{ $refund->provider_reference }}</div>
                                <div>Teyit tarihi {{ \Illuminate\Support\Carbon::parse($refund->confirmed_on)->format('d.m.Y') }}</div>
                            @endif
                        </details></td>
                        <td>
                            @if ($refund->decision === null && $canDecide)
                                <form method="post" action="{{ route('treasury.pos.refunds.decide', [$company, $receipt, $refund->id]) }}">
                                    @csrf
                                    <label class="form-label">Karar gerekçesi (ret için zorunlu)
                                        <input class="form-control form-control-sm" name="decision_reason" maxlength="500">
                                    </label>
                                    <button class="btn btn-sm btn-outline-primary" name="decision" value="approved">Onayla</button>
                                    <button class="btn btn-sm btn-outline-secondary" name="decision" value="rejected">Reddet</button>
                                </form>
                            @elseif ($refund->decision === 'approved' && $refund->confirmed_at === null && $canConfirm)
                                <form method="post" action="{{ route('treasury.pos.refunds.confirm', [$company, $receipt, $refund->id]) }}">
                                    @csrf
                                    <label class="form-label">Sağlayıcı teyit tarihi
                                        <input class="form-control form-control-sm" name="confirmed_on" type="text" maxlength="10" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" value="{{ old('confirmed_on', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                                    </label>
                                    <label class="form-label">Sağlayıcı iade referansı
                                        <input class="form-control form-control-sm" name="provider_reference" maxlength="64" value="{{ old('provider_reference') }}" required>
                                    </label>
                                    <div class="form-text mb-2">Sağlayıcıda tamamlanan iadenin referansını ve tarihini girin.</div>
                                    <button class="btn btn-sm btn-primary">Teyidi kaydet</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4">İade talebi yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a>@endif
    @if ($entries->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a>@endif
@endsection
