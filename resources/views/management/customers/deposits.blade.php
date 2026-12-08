@extends('management.layout')
@section('title', 'Ambalaj ve depozito')

@section('content')
    @php
        $money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2));
        $date = static fn ($value) => \Illuminate\Support\Carbon::parse($value)->format('d.m.Y');
        $timestamp = static fn ($value) => \Illuminate\Support\Carbon::parse($value, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i');
        $url = static fn ($target) => route('customers.deposits.index', [$company, $customer, 'tab' => $target]);
    @endphp
    <a href="{{ route('customers.index', $company) }}">Müşterilere dön</a>
    <h1 class="h3 my-3">{{ $name }} · Ambalaj ve depozito</h1>
    <nav class="nav nav-tabs mb-3" aria-label="Depozito kayıtları">
        <a class="nav-link @if ($tab === 'issues') active @endif" @if ($tab === 'issues') aria-current="page" @endif href="{{ $url('issues') }}">Gönderimler</a>
        <a class="nav-link @if ($tab === 'returns') active @endif" @if ($tab === 'returns') aria-current="page" @endif href="{{ $url('returns') }}">Teslim almalar ve iadeler</a>
    </nav>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @foreach (['package', 'issue', 'receive'] as $bag)
        @if ($errors->getBag($bag)->any())
            <ul class="alert alert-danger" role="alert">@foreach ($errors->getBag($bag)->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        @endif
    @endforeach
    @if ($canCreatePackage && $tab === 'issues')
        <details class="mb-3" @if ($errors->package->any()) open @endif>
            <summary>Ambalaj türü ekle</summary>
            <form class="row g-3 mt-1" method="post" action="{{ route('customers.deposits.packages.store', [$company, $customer]) }}">
                @csrf
                <label class="col-md-6 form-label">Ambalaj türü adı
                    <input class="form-control" name="package_name" maxlength="120" value="{{ old('package_name') }}" required>
                </label>
                <div class="col-12"><button class="btn btn-primary">Ambalaj türünü kaydet</button></div>
            </form>
        </details>
    @endif
    @if (($tab === 'issues' && $canIssue) || ($tab === 'returns' && $canReceive))
        @php($issuing = $tab === 'issues')
        <details class="mb-4" @if ($errors->getBag($issuing ? 'issue' : 'receive')->any()) open @endif>
            <summary>{{ $issuing ? 'Ambalaj gönderimi kaydet' : 'Fiziksel teslim alma kaydet' }}</summary>
            @if ($packages->isEmpty() || (!$issuing && $warehouses->isEmpty()))
                <p class="mt-2">{{ $packages->isEmpty() ? 'Önce bir ambalaj türü eklenmeli.' : 'Önce bir depo tanımlanmalı.' }}</p>
            @else
                <form class="row g-3 mt-1" method="post" action="{{ route($issuing ? 'customers.deposits.issues.store' : 'customers.deposits.returns.store', [$company, $customer]) }}">
                    @csrf
                    <input type="hidden" name="operation" value="{{ old('operation', (string) \Illuminate\Support\Str::uuid()) }}">
                    <label class="col-md-4 form-label">Ambalaj türü
                        <select class="form-select" name="package_id" required>
                            <option value="">Seçin</option>
                            @foreach ($packages as $package)<option value="{{ $package->id }}" @selected(old('package_id') == $package->id)>{{ $package->name }}</option>@endforeach
                        </select>
                    </label>
                    <label class="col-md-2 form-label">Adet
                        <input class="form-control" type="number" name="quantity" min="1" max="1000000" value="{{ old('quantity') }}" required>
                    </label>
                    <label class="col-md-3 form-label">Tarih
                        <input class="form-control" name="date" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" value="{{ old('date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                    </label>
                    @if ($issuing)
                        <label class="col-md-4 form-label">Birim depozito (TL)
                            <input class="form-control" name="unit_price" maxlength="13" inputmode="decimal" value="{{ old('unit_price') }}" required>
                            <span class="form-text">Ücretsiz emanet için 0 girin.</span>
                        </label>
                        <label class="col-md-5 form-label">Tahsilat hesabı
                            <select class="form-select" name="account_id">
                                <option value="">Ücretsiz emanet</option>
                                @foreach ($funds as $fund)<option value="{{ $fund->id }}" @selected(old('account_id') == $fund->id)>{{ $fund->name }} ({{ $fund->method === 'cash' ? 'Kasa' : 'Banka' }})</option>@endforeach
                            </select>
                        </label>
                    @else
                        @if ($canLinkOrder)
                            <label class="col-md-4 form-label">Sipariş Sıra No (isteğe bağlı)
                                <input class="form-control" type="number" name="order_id" min="1" value="{{ old('order_id') }}">
                                <a class="form-text" href="{{ route('customers.orders.index', [$company, $customer]) }}" target="_blank" rel="noopener">Müşterinin siparişlerini aç</a>
                            </label>
                        @endif
                        <label class="col-md-4 form-label">Teslim alan depo
                            <select class="form-select" name="warehouse_id" required>
                                <option value="">Seçin</option>
                                @foreach ($warehouses as $warehouse)<option value="{{ $warehouse->id }}" @selected(old('warehouse_id') == $warehouse->id)>{{ $warehouse->name }}</option>@endforeach
                            </select>
                        </label>
                        <label class="col-md-3 form-label">Ambalaj durumu
                            <select class="form-select" name="condition" required>
                                <option value="intact" @selected(old('condition') === 'intact')>Sağlam</option>
                                <option value="damaged" @selected(old('condition') === 'damaged')>Hasarlı</option>
                            </select>
                        </label>
                        <label class="col-md-5 form-label">Gerekçe (hasarlıysa zorunlu)
                            <input class="form-control" name="reason" maxlength="500" value="{{ old('reason') }}">
                        </label>
                    @endif
                    <div class="col-12"><button class="btn btn-primary">{{ $issuing ? 'Gönderimi kaydet' : 'Teslim almayı kaydet' }}</button></div>
                </form>
            @endif
        </details>
    @endif

    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr>
                <th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">Ambalaj türü</th><th scope="col">Adet</th>
                @if ($tab === 'issues')
                    <th scope="col">Açık adet</th><th scope="col">Birim depozito</th>
                @else
                    <th scope="col">Depo</th><th scope="col">Durum</th>
                @endif
                <th scope="col">Geçmiş</th>
                @if ($tab === 'returns' && $canReview)<th scope="col">Karar</th>@endif
            </tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        <td>{{ $date($tab === 'issues' ? $entry->issued_on : $entry->received_on) }}</td>
                        <td>{{ $entry->package_name }}</td>
                        <td>{{ $entry->quantity }}</td>
                        @if ($tab === 'issues')
                            <td>{{ $entry->quantity - $entry->allocated }}</td>
                            <td>{{ $money($entry->unit_cents) }} TL</td>
                            <td><details>
                                <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                                <div>{{ $entry->actor_name }} · {{ $timestamp($entry->recorded_at) }}</div>
                                <div>{{ $entry->fund_name ?? 'Ücretsiz emanet' }}</div>
                            </details></td>
                        @else
                            <td>{{ $entry->warehouse_name }}</td>
                            <td>
                                <div>{{ $entry->damaged ? 'Hasarlı' : 'Sağlam' }}</div>
                                <div>{{ match ($entry->decision) { 'approved' => 'Onaylandı', 'rejected' => 'Reddedildi', default => 'Onay bekliyor' } }}</div>
                            </td>
                            <td><details>
                                <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                                <div>{{ $entry->receiver_name }} · {{ $timestamp($entry->recorded_at) }}</div>
                                @if ($entry->order_id !== null)<div>Sipariş {{ $entry->order_id }}</div>@endif
                                @if ($entry->reason)<div>{{ $entry->reason }}</div>@endif
                                @if ($entry->decided_at)
                                    <div>{{ $entry->reviewer_name }} · {{ $timestamp($entry->decided_at) }}</div>
                                    @if ($entry->decision_reason)<div>{{ $entry->decision_reason }}</div>@endif
                                    @if ($entry->decision === 'approved')
                                        @if ($entry->order_offset_cents > 0)
                                            <div>{{ $money($entry->order_offset_cents) }} TL · Sipariş mahsubu</div>
                                        @else
                                            <div>{{ $money($entry->refund_cents ?? 0) }} TL @if ($entry->fund_name) · {{ $entry->fund_name }} @endif</div>
                                        @endif
                                    @endif
                                @endif
                            </details></td>
                            @if ($canReview)
                                <td>@if ($entry->decision === null)<a href="{{ route('customers.deposits.returns.review', [$company, $customer, $entry->id]) }}">İade kararını aç</a>@endif</td>
                            @endif
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $tab === 'returns' && $canReview ? 8 : 7 }}">Henüz kayıt yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a>@endif
    @if ($entries->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a>@endif
@endsection
