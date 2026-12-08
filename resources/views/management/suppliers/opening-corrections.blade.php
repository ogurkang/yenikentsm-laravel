@extends('management.layout')
@section('title', 'Açılış düzeltmeleri')

@section('content')
    <a href="{{ route($module.'.account', [$company, $record]) }}">Cari hesaba dön</a>
    <h1 class="h3 my-3">{{ $name }} · Açılış düzeltmeleri</h1>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canRequest)
        <form class="row g-3 mb-4" method="post" action="{{ route($module.'.openings.corrections.store', [$company, $record]) }}">
            @csrf
            <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
            <label class="col-md-3 form-label">Yeni açılış bakiyesi (TL, alacak için eksi)
                <input class="form-control" name="target" maxlength="14" inputmode="decimal" value="{{ old('target') }}" required>
            </label>
            <label class="col-md-7 form-label">Gerekçe
                <input class="form-control" name="reason" maxlength="500" value="{{ old('reason') }}" required>
            </label>
            <div class="col-12"><button class="btn btn-primary">Onaya gönder</button></div>
        </form>
    @endif
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Önceki (TL)</th><th scope="col">Yeni (TL)</th><th scope="col">Durum</th><th scope="col">Geçmiş</th><th scope="col">Karar</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        @foreach ([$entry->previous_cents, $entry->target_cents] as $cents)
                            <td>{{ str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)) }}</td>
                        @endforeach
                        <td>{{ match ($entry->decision) { 'approved' => 'Onaylandı', 'rejected' => 'Reddedildi', default => 'Onay bekliyor' } }}</td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                            <div>{{ $entry->requester_name }} · {{ \Illuminate\Support\Carbon::parse($entry->requested_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                            <div>{{ $entry->reason }}</div>
                            @if ($entry->decided_at)
                                <div>{{ $entry->reviewer_name }} · {{ \Illuminate\Support\Carbon::parse($entry->decided_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @if ($entry->decision_reason) <div>{{ $entry->decision_reason }}</div> @endif
                            @endif
                        </details></td>
                        <td>
                            @if ($canDecide && $entry->decision === null)
                                <form method="post" action="{{ route($module.'.openings.corrections.decide', [$company, $record, $entry->id]) }}">
                                    @csrf
                                    <label class="form-label">Karar notu (ret için zorunlu)
                                        <input class="form-control form-control-sm" name="decision_reason" maxlength="500">
                                    </label>
                                    <button class="btn btn-sm btn-outline-primary" name="decision" value="approved">Onayla</button>
                                    <button class="btn btn-sm btn-outline-secondary" name="decision" value="rejected">Reddet</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">Düzeltme talebi yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a> @endif
    @if ($entries->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a> @endif
@endsection

