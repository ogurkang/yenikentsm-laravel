@extends('management.layout')
@section('title', $entry ? 'Araç düzenle' : 'Araç ekle')

@section('content')
    <a href="{{ route('vehicles.index', $company) }}">Araçlara dön</a>
    <h1 class="h3 my-3">{{ $entry ? 'Araç düzenle' : 'Araç ekle' }}</h1>
    @if ($errors->any())<ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>@endif
    <form class="row g-3" method="post" action="{{ $entry ? route('vehicles.update', [$company, $entry->id]) : route('vehicles.store', $company) }}">
        @csrf
        @if ($entry) @method('PATCH') @endif
        <div class="col-md-4"><label class="form-label" for="plate">Plaka</label><input class="form-control" id="plate" name="plate" maxlength="16" value="{{ old('plate', $entry?->plate) }}" placeholder="54AB123" required></div>
        <div class="col-md-4"><label class="form-label" for="brand">Marka</label><input class="form-control" id="brand" name="brand" maxlength="100" value="{{ old('brand', $entry?->brand) }}"></div>
        <div class="col-md-4"><label class="form-label" for="model">Model</label><input class="form-control" id="model" name="model" maxlength="100" value="{{ old('model', $entry?->model) }}"></div>
        <div class="col-md-4"><label class="form-label" for="current_km">Mevcut kilometre</label><input class="form-control" id="current_km" name="current_km" type="number" min="0" value="{{ old('current_km', $entry?->current_km) }}"></div>
        <div class="col-md-4"><label class="form-label" for="maintenance_due">Bakım tarihi</label><input class="form-control" id="maintenance_due" name="maintenance_due" type="date" value="{{ old('maintenance_due', $entry?->maintenance_due) }}"></div>
        <div class="col-md-4"><label class="form-label" for="inspection_due">Muayene tarihi</label><input class="form-control" id="inspection_due" name="inspection_due" type="date" value="{{ old('inspection_due', $entry?->inspection_due) }}"></div>
        <div class="col-md-6"><label class="form-label" for="max_volume_liters">Azami hacim (litre)</label><input class="form-control" id="max_volume_liters" name="max_volume_liters" type="number" step="0.001" min="0.001" value="{{ old('max_volume_liters', $entry?->max_volume_liters) }}"></div>
        <div class="col-md-6"><label class="form-label" for="max_weight_kg">Azami ağırlık (kg)</label><input class="form-control" id="max_weight_kg" name="max_weight_kg" type="number" step="0.001" min="0.001" value="{{ old('max_weight_kg', $entry?->max_weight_kg) }}"></div>
        @php($selectedDays = old('working_days', $entry?->working_days ? json_decode($entry->working_days, true) : []))`n        <div class="col-12"><label class="form-label d-block">Çalışma günleri</label>@foreach ([1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar'] as $day => $label)<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="working_days[]" value="{{ $day }}" @checked(in_array($day, $selectedDays))> {{ $label }}</label>@endforeach</div>`n        <div class="col-md-3"><label class="form-label" for="working_start">Çalışma başlangıcı</label><input class="form-control" id="working_start" name="working_start" type="time" step="60" value="{{ old('working_start', substr((string) $entry?->working_start, 0, 5)) }}"></div>`n        <div class="col-md-3"><label class="form-label" for="working_end">Çalışma bitişi</label><input class="form-control" id="working_end" name="working_end" type="time" step="60" value="{{ old('working_end', substr((string) $entry?->working_end, 0, 5)) }}"></div>`n        <div class="col-12"><input type="hidden" name="active" value="0"><label><input class="form-check-input" type="checkbox" name="active" value="1" @checked(old('active', $entry?->active ?? true))> Etkin</label></div>
        <div class="col-12"><button class="btn btn-primary">Kaydet</button></div>
    </form>
@endsection
