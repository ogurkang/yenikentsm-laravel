@extends('management.layout')
@section('title', 'Boş ambalaj stoku')

@section('content')
    <a href="{{ route('management.dashboard', $company) }}">Yönetim ekranına dön</a>
    <h1 class="h3 my-3">Boş ambalaj stoku</h1>
    @if (session('status'))<p class="alert alert-success" role="status">{{ session('status') }}</p>@endif
    @foreach ($errors->getBags() as $bag)
        @if ($bag->any())
            <ul class="alert alert-danger" role="alert">
                @foreach ($bag->all() as $message)<li>{{ $message }}</li>@endforeach
            </ul>
        @endif
    @endforeach

    @if ($canCreateVehicle)
        <details class="mb-3" @if ($errors->vehicle->any()) open @endif>
            <summary>Araç ekle</summary>
            <form class="row g-3 mt-1" action="{{ route('empty_packages.vehicles.store', $company) }}" method="post">
                @csrf
                <label class="col-md-4 form-label">Plaka
                    <input class="form-control" name="plate" maxlength="24" placeholder="54 AB 123" value="{{ old('plate') }}" required>
                </label>
                <div class="col-12"><button class="btn btn-primary">Aracı kaydet</button></div>
            </form>
        </details>
    @endif

    @if ($location === null)
        <p>Boş ambalaj stokunu görüntülemek için bir depo veya araç tanımlayın.</p>
    @else
        <form class="d-flex flex-wrap align-items-end gap-2 mb-3" method="get" action="{{ route('empty_packages.index', $company) }}">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <label class="form-label mb-0">Depo veya araç
                <select class="form-select" name="location">
                    @foreach ($locations as $key => $label)<option value="{{ $key }}" @selected($location === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <button class="btn btn-outline-primary">Konumu göster</button>
        </form>
        <h2 class="h5">{{ $locations[$location] }}</h2>

        @if ($canOpen || $canTransfer)
            @if ($packages->isEmpty())
                <p>Açılış veya transfer kaydı için önce bir ambalaj türü tanımlayın.</p>
            @else
                @foreach (['opening' => $canOpen, 'transfer' => $canTransfer && $locations->count() > 1] as $kind => $allowed)
                    @continue(!$allowed)
                    @php($opening = $kind === 'opening')
                    @php($activeForm = old('kind') === $kind)
                    <details class="mb-3" @if ($errors->getBag($kind)->any()) open @endif>
                        <summary>{{ $opening ? 'Açılış stoku kaydet' : 'Boş ambalaj transfer et' }}</summary>
                        <form class="row g-3 mt-1" action="{{ route('empty_packages.movements.store', $company) }}" method="post">
                            @csrf
                            <input type="hidden" name="kind" value="{{ $kind }}">
                            <input type="hidden" name="location" value="{{ $location }}">
                            <input type="hidden" name="operation" value="{{ $activeForm ? old('operation', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
                            @if (!$opening)
                                <label class="col-md-4 form-label">Hedef depo veya araç
                                    <select class="form-select" name="destination" required>
                                        <option value="">Seçin</option>
                                        @foreach ($locations as $key => $label)
                                            @if ($key !== $location)<option value="{{ $key }}" @selected($activeForm && old('destination') === $key)>{{ $label }}</option>@endif
                                        @endforeach
                                    </select>
                                </label>
                            @endif
                            <label class="col-md-4 form-label">Ambalaj türü
                                <select class="form-select" name="package_id" required>
                                    <option value="">Seçin</option>
                                    @foreach ($packages as $package)<option value="{{ $package->id }}" @selected($activeForm && old('package_id') == $package->id)>{{ $package->name }}</option>@endforeach
                                </select>
                            </label>
                            <label class="col-md-3 form-label">Durum
                                <select class="form-select" name="condition">
                                    <option value="intact">Sağlam</option>
                                    <option value="damaged" @selected($activeForm && old('condition') === 'damaged')>Hasarlı</option>
                                </select>
                            </label>
                            <label class="col-md-2 form-label">Adet
                                <input class="form-control" type="number" name="quantity" min="1" max="1000000" value="{{ $activeForm ? old('quantity') : '' }}" required>
                            </label>
                            <label class="col-md-5 form-label">{{ $opening ? 'Açılış dayanağı' : 'İşlem notu' }}
                                <input class="form-control" name="reason" maxlength="500" value="{{ $activeForm ? old('reason') : '' }}" @if ($opening) required @endif>
                            </label>
                            <div class="col-12"><button class="btn btn-primary">{{ $opening ? 'Açılışı kaydet' : 'Transferi kaydet' }}</button></div>
                        </form>
                    </details>
                @endforeach
            @endif
        @endif

        <nav class="nav nav-tabs mb-3" aria-label="Boş ambalaj kayıtları">
            @foreach (['balances' => 'Stok bakiyesi', 'history' => 'Hareketler'] as $key => $label)
                <a class="nav-link @if ($tab === $key) active @endif" @if ($tab === $key) aria-current="page" @endif href="{{ route('empty_packages.index', [$company, 'location' => $location, 'tab' => $key]) }}">{{ $label }}</a>
            @endforeach
        </nav>
        <div class="table-responsive">
            <table class="table align-middle">
                @if ($tab === 'balances')
                    <thead><tr><th scope="col">Sıra No</th><th scope="col">Ambalaj türü</th><th scope="col">Sağlam adet</th><th scope="col">Hasarlı adet</th></tr></thead>
                    <tbody>
                        @forelse ($entries as $entry)
                            <tr><td>{{ $entry->package_id }}</td><td>{{ $entry->package_name }}</td><td>{{ $entry->intact_quantity }}</td><td>{{ $entry->damaged_quantity }}</td></tr>
                        @empty
                            <tr><td colspan="4">Bu konumda boş ambalaj stoku yok.</td></tr>
                        @endforelse
                    </tbody>
                @else
                    <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">Ambalaj türü</th><th scope="col">Durum</th><th scope="col">Hareket</th><th scope="col">Adet</th><th scope="col">Geçmiş</th></tr></thead>
                    <tbody>
                        @forelse ($entries as $entry)
                            @php($recordedAt = \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul'))
                            <tr>
                                <td>{{ $entry->event_id }}</td>
                                <td>{{ $entry->effective_date ? \Illuminate\Support\Carbon::parse($entry->effective_date)->format('d.m.Y') : $recordedAt->format('d.m.Y') }}</td>
                                <td>{{ $entry->package_name }}</td>
                                <td>{{ $entry->package_condition === 'intact' ? 'Sağlam' : 'Hasarlı' }}</td>
                                <td>{{ match ($entry->event_kind) { 'opening' => 'Açılış', 'receipt' => 'Müşteriden teslim alma', default => $entry->signed_quantity > 0 ? 'Transfer girişi' : 'Transfer çıkışı' } }}</td>
                                <td>{{ $entry->signed_quantity > 0 ? '+' : '' }}{{ $entry->signed_quantity }}</td>
                                <td><details>
                                    <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                                    <div>{{ $entry->actor_name }} · {{ $recordedAt->format('d.m.Y H:i') }}</div>
                                    @if ($entry->warehouse_name)<div>Depo · {{ $entry->warehouse_name }}</div>@endif
                                    @if ($entry->vehicle_plate)<div>Araç · {{ $entry->vehicle_plate }}</div>@endif
                                    @if ($entry->reason)<div>{{ $entry->reason }}</div>@endif
                                </details></td>
                            </tr>
                        @empty
                            <tr><td colspan="7">Bu konumda hareket yok.</td></tr>
                        @endforelse
                    </tbody>
                @endif
            </table>
        </div>
        @if ($entries->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a>@endif
        @if ($entries->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a>@endif
    @endif
@endsection
