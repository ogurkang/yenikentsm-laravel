@extends('management.layout')
@section('title', 'Kasa ve banka dönemleri')

@section('content')
    <a href="{{ route('treasury.index', $company) }}">Kasa ve bankaya dön</a>
    <h1 class="h3 my-3">Kasa ve banka dönemleri</h1>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canManage)
        <form class="row g-3 mb-4" method="post" action="{{ route('treasury.periods.change', $company) }}">
            @csrf
            <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
            <label class="col-md-3 form-label">Ay
                <input class="form-control" name="period" type="month" value="{{ old('period', now('Europe/Istanbul')->format('Y-m')) }}" required>
            </label>
            <label class="col-md-3 form-label">İşlem
                <select class="form-select" name="action">
                    <option value="closed">Dönemi kapat</option>
                    <option value="opened" @selected(old('action') === 'opened')>Dönemi yeniden aç</option>
                </select>
            </label>
            <label class="col-md-6 form-label">Gerekçe
                <input class="form-control" name="reason" maxlength="500" value="{{ old('reason') }}" required>
            </label>
            <div class="col-12"><button class="btn btn-primary">Dönem durumunu kaydet</button></div>
        </form>
    @endif
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Dönem</th><th scope="col">İşlem</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td><td>{{ $entry->period }}</td><td>{{ $entry->action === 'closed' ? 'Kapatıldı' : 'Yeniden açıldı' }}</td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                            <div>{{ $entry->actor_name }} · {{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                            <div>{{ $entry->reason }}</div>
                        </details></td>
                    </tr>
                @empty
                    <tr><td colspan="4">Dönem işlemi yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a> @endif
    @if ($entries->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a> @endif
@endsection
