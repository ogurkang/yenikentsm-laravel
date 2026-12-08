@extends('management.layout')
@section('title', 'Kasa sayımları')

@section('content')
    <a href="{{ route('treasury.statement', [$company, $fund->id]) }}">Hesap hareketlerine dön</a>
    <h1 class="h3 my-3">{{ $fund->name }} · Kasa sayımları</h1>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canRecord)
        <form class="row g-3 mb-4" method="post" action="{{ route('treasury.cash_counts.store', [$company, $fund->id]) }}">
            @csrf
            <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
            <label class="col-md-3 form-label">Gün sonu sayım tarihi
                <input class="form-control" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" name="count_date" value="{{ old('count_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
            </label>
            <label class="col-md-3 form-label">Sayılan nakit (TL)
                <input class="form-control" name="counted" maxlength="13" inputmode="decimal" value="{{ old('counted') }}" required>
            </label>
            <label class="col-md-6 form-label">Fark varsa gerekçe
                <input class="form-control" name="reason" maxlength="500" value="{{ old('reason') }}">
            </label>
            <div class="col-12"><button class="btn btn-primary">Sayımı kaydet</button></div>
        </form>
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">Kayıtlı (TL)</th><th scope="col">Sayılan (TL)</th><th scope="col">Fark (TL)</th><th scope="col">Durum</th><th scope="col">Geçmiş</th><th scope="col">Karar</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($entry->count_date)->format('d.m.Y') }}</td>
                        @foreach ([$entry->expected_cents, $entry->counted_cents, $entry->counted_cents - $entry->expected_cents] as $cents)
                            <td>{{ str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)) }}</td>
                        @endforeach
                        <td>{{ match ($entry->decision) { 'matched' => 'Fark yok', 'approved' => 'Onaylandı', 'rejected' => 'Reddedildi', default => 'Onay bekliyor' } }}</td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                            <div>{{ $entry->requester_name }} · {{ \Illuminate\Support\Carbon::parse($entry->requested_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                            @if ($entry->reason) <div>{{ $entry->reason }}</div> @endif
                            @if ($entry->decided_at)
                                <div>{{ $entry->reviewer_name }} · {{ \Illuminate\Support\Carbon::parse($entry->decided_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @if ($entry->decision_reason) <div>{{ $entry->decision_reason }}</div> @endif
                            @endif
                        </details></td>
                        <td>
                            @if ($canDecide && $entry->decision === null)
                                <form method="post" action="{{ route('treasury.cash_counts.decide', [$company, $fund->id, $entry->id]) }}">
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
                    <tr><td colspan="8">Kasa sayımı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a> @endif
    @if ($entries->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a> @endif
@endsection
