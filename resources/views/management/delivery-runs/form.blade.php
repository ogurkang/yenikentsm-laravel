@extends('management.layout')
@section('title', $entry ? 'Sefer planını düzenle' : 'Sefer planı ekle')
@section('content')
    <a href="{{ route('delivery_runs.index', $company) }}">Dağıtım planına dön</a><h1 class="h3 my-3">{{ $entry ? 'Sefer planını düzenle' : 'Sefer planı ekle' }}</h1>
    @if ($errors->any())<ul class="alert alert-danger">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>@endif
    <form class="row g-3" method="post" action="{{ $entry ? route('delivery_runs.update', [$company, $entry->id]) : route('delivery_runs.store', $company) }}" id="delivery-run-form">@csrf @if ($entry) @method('PATCH') @endif
        <div class="col-md-6"><label class="form-label" for="title">Sefer adı</label><input class="form-control" id="title" name="title" value="{{ old('title', $entry?->title) }}" required></div>
        <div class="col-md-3"><label class="form-label" for="service_date">Tarih</label><input class="form-control" id="service_date" name="service_date" type="date" value="{{ old('service_date', $entry?->service_date) }}" required></div>
        <div class="col-md-3"><label class="form-label" for="vehicle_id">Araç</label><select class="form-select" id="vehicle_id" name="vehicle_id" required><option value="">Seçin</option>@foreach ($vehicles as $vehicle)<option value="{{ $vehicle->id }}" @selected(old('vehicle_id', $entry?->vehicle_id) == $vehicle->id)>{{ $vehicle->plate }} — {{ $vehicle->brand }} {{ $vehicle->model }}</option>@endforeach</select></div>
        <div class="col-md-6"><label class="form-label" for="delivery_region">Dağıtım bölgesi</label><input class="form-control" id="delivery_region" name="delivery_region" value="{{ old('delivery_region', $entry?->delivery_region) }}" placeholder="Örn. Merkez"><small class="text-muted">Bölge yazarsanız yalnızca aynı bölgedeki adresli siparişleri seçin.</small></div>
        <div class="col-md-3"><label class="form-label" for="start_time">Başlangıç saati — seçiniz</label><input class="form-control" id="start_time" name="start_time" type="time" step="60" placeholder="SS:DD" value="{{ old('start_time', $entry?->start_time) }}"><small class="text-muted">Boş bırakabilir veya alana tıklayıp saat ve dakika seçebilirsiniz.</small></div>
        <div class="col-md-3"><label class="form-label" for="end_time">Bitiş saati — seçiniz</label><input class="form-control" id="end_time" name="end_time" type="time" step="60" placeholder="SS:DD" value="{{ old('end_time', $entry?->end_time) }}"><small class="text-muted">Boş bırakabilir veya alana tıklayıp saat ve dakika seçebilirsiniz.</small></div>
        <div class="col-md-3"><label class="form-label" for="status">Durum</label><select class="form-select" id="status" name="status"><option value="draft" @selected(old('status', $entry?->status ?? 'draft') === 'draft')>Taslak</option><option value="published" @selected(old('status', $entry?->status) === 'published')>Yayınlandı</option><option value="cancelled" @selected(old('status', $entry?->status) === 'cancelled')>İptal</option></select></div>
        <div class="col-12"><label class="form-label d-block">Dağıtıcılar</label>@forelse ($availableDistributors as $distributor)<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="distributors[]" value="{{ $distributor->id }}" @checked(in_array($distributor->id, old('distributors', $selectedDistributors)))> {{ $distributor->name }}</label>@empty<span class="text-muted">Bu firmada dağıtıcı profiline atanmış kullanıcı yok.</span>@endforelse</div>
        @if ($availableDistributors->isNotEmpty())<div class="col-12"><details><summary>Dağıtıcı uygunluk takvimleri</summary><div class="mt-2">@foreach ($availableDistributors as $distributor) @php($availability = $distributorAvailabilities->get($distributor->id))<div class="border rounded p-2 mb-2"><strong>{{ $distributor->name }}</strong><input type="hidden" name="availability[{{ $distributor->id }}][active]" value="0"><label class="form-check form-check-inline ms-2"><input class="form-check-input" type="checkbox" name="availability[{{ $distributor->id }}][active]" value="1" @checked(old('availability.'.$distributor->id.'.active', $availability?->active ?? false))> Takvimi etkin</label><div class="small text-muted">Günler (1=Pzt, 7=Paz): @foreach (range(1, 7) as $day)<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="availability[{{ $distributor->id }}][working_days][]" value="{{ $day }}" @checked(in_array($day, old('availability.'.$distributor->id.'.working_days', $availability?->working_days ? json_decode($availability->working_days, true) : [])))>{{ $day }}</label>@endforeach</div><div class="row g-2"><div class="col-md-3"><input class="form-control form-control-sm" type="time" name="availability[{{ $distributor->id }}][working_start]" value="{{ old('availability.'.$distributor->id.'.working_start', $availability?->working_start ? substr($availability->working_start, 0, 5) : '') }}" placeholder="Başlangıç"></div><div class="col-md-3"><input class="form-control form-control-sm" type="time" name="availability[{{ $distributor->id }}][working_end]" value="{{ old('availability.'.$distributor->id.'.working_end', $availability?->working_end ? substr($availability->working_end, 0, 5) : '') }}" placeholder="Bitiş"></div></div></div>@endforeach</div></details></div>@endif
        <div class="col-12"><label class="form-label d-block">Siparişler ve teslimat sırası</label><p class="text-muted small">Sipariş kutusunu işaretleyin. Sıralamayı değiştirmek için satırdaki düğmeleri kullanın.</p><div id="delivery-order-list">@forelse ($availableOrders as $order)<div class="delivery-order-row border rounded p-2 mb-2" data-order-id="{{ $order->id }}"><div class="d-flex flex-wrap align-items-center gap-2"><label class="form-check flex-grow-1 mb-0"><input class="form-check-input delivery-order-check" type="checkbox" name="orders[]" value="{{ $order->id }}" @checked(in_array($order->id, old('orders', $selectedOrders)))> #{{ $order->id }} — {{ $order->name }} @if ($order->preferred_date)<small class="text-muted">({{ $order->preferred_date }})</small>@endif</label><input class="delivery-order-sequence" type="hidden" name="order_sequence[{{ $order->id }}]" value="{{ old('order_sequence.'.$order->id, $order->delivery_sequence) }}"><div class="btn-group btn-group-sm" role="group" aria-label="Sipariş sırasını değiştir"><button class="btn btn-outline-secondary order-move" type="button" data-move="first" aria-label="Başa al">İlk</button><button class="btn btn-outline-secondary order-move" type="button" data-move="up" aria-label="Yukarı taşı">↑</button><button class="btn btn-outline-secondary order-move" type="button" data-move="down" aria-label="Aşağı taşı">↓</button><button class="btn btn-outline-secondary order-move" type="button" data-move="last" aria-label="Sona taşı">Son</button></div></div></div>@empty<span class="text-muted">Bu firma için planlanabilir açık sipariş yok.</span>@endforelse</div></div>
        <div class="col-12"><label class="form-label" for="note">Not</label><textarea class="form-control" id="note" name="note" rows="3">{{ old('note', $entry?->note) }}</textarea></div>
        <div class="col-12"><button class="btn btn-primary">Kaydet</button></div>
    </form>
    <script>
        (() => {
            const list = document.getElementById('delivery-order-list');
            const form = document.getElementById('delivery-run-form');
            if (!list || !form) return;
            const refreshSequences = () => {
                let position = 1;
                list.querySelectorAll('.delivery-order-row').forEach((row) => {
                    if (row.querySelector('.delivery-order-check').checked) {
                        row.querySelector('.delivery-order-sequence').value = position++;
                    }
                });
            };
            list.addEventListener('click', (event) => {
                const button = event.target.closest('.order-move');
                if (!button) return;
                const row = button.closest('.delivery-order-row');
                if (button.dataset.move === 'first') list.prepend(row);
                if (button.dataset.move === 'last') list.append(row);
                if (button.dataset.move === 'up' && row.previousElementSibling) list.insertBefore(row, row.previousElementSibling);
                if (button.dataset.move === 'down' && row.nextElementSibling) list.insertBefore(row.nextElementSibling, row);
                refreshSequences();
            });
            list.addEventListener('change', refreshSequences);
            form.addEventListener('submit', refreshSequences);
            refreshSequences();
        })();
    </script>
@endsection
