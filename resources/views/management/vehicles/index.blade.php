@extends('management.layout')
@section('title', 'Araçlar ve dağıtım')

@section('content')
    <a href="{{ route('management.dashboard', $company) }}">Yönetim ekranına dön</a>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 my-3">
        <h1 class="h3 mb-0">Araçlar ve dağıtım</h1>
        <a class="btn btn-primary" href="{{ route('vehicles.create', $company) }}">Araç ekle</a>
    </div>
    @if (session('status'))<p class="alert alert-success" role="status">{{ session('status') }}</p>@endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th>Sıra No</th><th>Plaka</th><th>Marka / model</th><th>Kilometre</th><th>Kapasite</th><th>Durum</th><th></th></tr></thead>
            <tbody>
                @forelse ($vehicles as $vehicle)
                    <tr>
                        <td>{{ $vehicle->id }}</td><td>{{ $vehicle->plate }}</td>
                        <td>{{ trim(($vehicle->brand ?? '').' '.($vehicle->model ?? '')) ?: '—' }}</td>
                        <td>{{ $vehicle->current_km !== null ? number_format($vehicle->current_km, 0, ',', '.') : '—' }}</td>
                        <td>{{ $vehicle->max_volume_liters !== null ? $vehicle->max_volume_liters.' L' : '—' }}{{ $vehicle->max_weight_kg !== null ? ' · '.$vehicle->max_weight_kg.' kg' : '' }}</td>
                        <td>{{ $vehicle->active ? 'Etkin' : 'Pasif' }}</td>
                        <td><a href="{{ route('vehicles.edit', [$company, $vehicle->id]) }}">Düzenle</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7">Henüz araç kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($vehicles->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $vehicles->previousPageUrl() }}">Önceki</a>@endif
    @if ($vehicles->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $vehicles->nextPageUrl() }}">Sonraki</a>@endif
@endsection
