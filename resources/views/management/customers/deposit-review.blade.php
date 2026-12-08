@extends('management.layout')
@section('title', 'Depozito iade kararı')

@section('content')
    @php($money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of($cents)->multipliedBy('0.01')->toScale(2)).' TL')
    <a href="{{ route('customers.deposits.index', [$company, $customer, 'tab' => 'returns']) }}">Teslim almalara dön</a>
    <h1 class="h3 my-3">{{ $name }} · İade kararı</h1>
    <dl class="row">
        <dt class="col-sm-3">Sıra No</dt><dd class="col-sm-9">{{ $entry->id }}</dd>
        <dt class="col-sm-3">Ambalaj</dt><dd class="col-sm-9">{{ $entry->quantity }} adet · {{ $entry->package_name }} · {{ $entry->damaged ? 'Hasarlı' : 'Sağlam' }}</dd>
        <dt class="col-sm-3">Teslim alma</dt><dd class="col-sm-9">{{ \Illuminate\Support\Carbon::parse($entry->received_on)->format('d.m.Y') }} · {{ $entry->warehouse_name }}</dd>
        @if ($entry->reason)<dt class="col-sm-3">Gerekçe</dt><dd class="col-sm-9">{{ $entry->reason }}</dd>@endif
        @if ($linkedOrder)
            <dt class="col-sm-3">Bağlı sipariş</dt><dd class="col-sm-9"><a href="{{ route('customers.orders.show', [$company, $customer, $linkedOrder->id]) }}">Sipariş {{ $linkedOrder->id }}</a></dd>
            @if ($orderRemaining !== null)<dt class="col-sm-3">Siparişin kalan tutarı</dt><dd class="col-sm-9">{{ $money($orderRemaining) }}</dd>@endif
        @endif
    </dl>
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif

    @if ($entry->decision !== null)
        <p>{{ $entry->decision === 'approved' ? 'Bu iade onaylandı.' : 'Bu iade reddedildi.' }}</p>
    @elseif (!$canDecide)
        <p class="alert alert-warning">Kendi teslim aldığınız ambalaj için bir başka yöneticiye başvurun.</p>
    @else
        @if ($quote === null)
            <p class="alert alert-warning">Bu tarihte müşterinin açık ambalaj adedi iade için yetersiz. Gönderim kayıtlarını kontrol edin.</p>
        @else
            <p class="fs-5">İade tutarı <strong>{{ $money($quote) }}</strong></p>
            @if ($canOffset)
                <form class="mb-3" method="post" action="{{ route('customers.deposits.returns.decide', [$company, $customer, $entry->id]) }}">
                    @csrf
                    <input type="hidden" name="expected_cents" value="{{ $quote }}">
                    <input type="hidden" name="offset" value="1">
                    <button class="btn btn-outline-primary" name="decision" value="approved">Siparişe mahsup et</button>
                </form>
            @elseif ($linkedOrder && $quote->isPositive())
                <p>Bağlı sipariş bu tutarın tamamını karşılamıyor veya mahsup için açık değil. Kasa ya da banka üzerinden iade yapılabilir.</p>
            @endif
            @if ($quote->isPositive() && $funds->isEmpty())
                <p>Kasa veya banka iadesi için önce bir ödeme hesabı tanımlanmalı.</p>
            @else
                <form class="row g-3 mb-4" method="post" action="{{ route('customers.deposits.returns.decide', [$company, $customer, $entry->id]) }}">
                    @csrf
                    <input type="hidden" name="expected_cents" value="{{ $quote }}">
                    @if ($quote->isPositive())
                        <label class="col-md-5 form-label">İade ödeme hesabı
                            <select class="form-select" name="account_id" required>
                                <option value="">Seçin</option>
                                @foreach ($funds as $fund)<option value="{{ $fund->id }}" @selected(old('account_id') == $fund->id)>{{ $fund->name }} ({{ $fund->method === 'cash' ? 'Kasa' : 'Banka' }})</option>@endforeach
                            </select>
                        </label>
                        <p class="form-text mb-0">Onay, kasa veya banka ödeme kaydını oluşturur. Fiziksel ödeme veya banka transferi ayrıca yapılır.</p>
                    @endif
                    <div class="col-12"><button class="btn btn-primary" name="decision" value="approved">İadeyi onayla</button></div>
                </form>
            @endif
        @endif
        <form class="row g-3" method="post" action="{{ route('customers.deposits.returns.decide', [$company, $customer, $entry->id]) }}">
            @csrf
            <label class="col-md-7 form-label">Ret gerekçesi
                <input class="form-control" name="decision_reason" maxlength="500" value="{{ old('decision_reason') }}" required>
            </label>
            <div class="col-12"><button class="btn btn-outline-danger" name="decision" value="rejected">İadeyi reddet</button></div>
        </form>
    @endif
@endsection
