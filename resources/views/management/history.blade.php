@extends('management.layout')
@section('title', 'Firma işlem geçmişi')

@section('content')
    <a href="{{ auth()->user()->isPlatformAdmin() ? route('companies.index') : route('management.dashboard', $company) }}">{{ auth()->user()->isPlatformAdmin() ? '‹ Firmalara dön' : 'Yönetim ekranına dön' }}</a>
    <h1 class="h3 mt-3">Firma işlem geçmişi</h1>
    <div class="table-responsive">
        <table class="table" id="company-history" data-source="{{ route('management.history.data', $company) }}">
            <thead><tr><th scope="col">Tarih ve saat</th><th scope="col">İşlemi yapan</th><th scope="col">Eski ad</th><th scope="col">Yeni ad</th></tr></thead>
            <tbody>
                @foreach ($entries as $entry)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i:s') }}</td>
                        <td>{{ $entry->actor_name }}</td>
                        <td>{{ $entry->previous_name }}</td>
                        <td>{{ $entry->new_name }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div id="history-fallback">
    @if ($entries->isEmpty())
        <p>Henüz ad değişikliği kaydı yok.</p>
    @endif
    @if ($entries->previousPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a>
    @endif
    @if ($entries->nextPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a>
    @endif
    </div>
@endsection


