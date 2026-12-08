@extends('management.layout')
@section('title', 'Tedarikçi iadeleri')

@section('content')
    <a href="{{ route('stock.purchases.show', [$company, $warehouse, $purchase]) }}">Alım belgesine dön</a>
    <h1 class="h3 my-3">{{ $document }} · Tedarikçi iadeleri</h1>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif
    @if ($selected > 0)
        <p><a href="{{ route('stock.supplier_returns.index', [$company, $warehouse, $purchase]) }}">Belgedeki tüm iadeler</a></p>
    @endif
    @if ($canCreate && $selected <= 0)
        <form method="post" class="row g-3 mb-4" action="{{ route('stock.supplier_returns.store', [$company, $warehouse, $purchase]) }}">
            @csrf
            <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
            <label class="col-md-5 form-label">Alım kalemi
                <select class="form-select" name="receipt_movement_id" required>
                    <option value="">Ürün seçin</option>
                    @foreach ($lines as $line)
                        @php($remaining = $line->quantity - $line->returned_quantity)
                        <option value="{{ $line->id }}" @disabled($remaining === 0) @selected((string) old('receipt_movement_id') === (string) $line->id)>
                            {{ $line->name }} · Belgeden kalan {{ $remaining }} adet
                        </option>
                    @endforeach
                </select>
            </label>
            <label class="col-md-2 form-label">İade adedi
                <input class="form-control" type="number" name="quantity" min="1" max="1000000000" value="{{ old('quantity') }}" required>
            </label>
            <label class="col-md-5 form-label">İade gerekçesi
                <input class="form-control" name="reason" maxlength="500" value="{{ old('reason') }}" required>
            </label>
            <div class="col-12"><button class="btn btn-primary" type="submit">Onaya gönder</button></div>
        </form>
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Ürün</th><th scope="col">Adet</th><th scope="col">Durum</th><th scope="col">Karar</th></tr></thead>
            <tbody>
                @forelse ($returns as $entry)
                    <tr>
                        <td>
                            {{ $entry->id }}
                            <details @if ($selected > 0) open @endif>
                                <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                                <div>{{ $entry->requester_name }} · {{ \Illuminate\Support\Carbon::parse($entry->requested_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                <div>{{ $entry->reason }}</div>
                                @if ($entry->decided_at)
                                    <div>{{ $entry->reviewer_name }} · {{ \Illuminate\Support\Carbon::parse($entry->decided_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                    @if ($entry->decision_reason) <div>{{ $entry->decision_reason }}</div> @endif
                                @endif
                            </details>
                        </td>
                        <td>{{ $entry->product_name }}</td><td>{{ $entry->quantity }}</td>
                        <td>
                            @if ($entry->decision === 'approved')
                                Stoktan çıktı · FIFO {{ str_replace('.', ',', (string) $entry->cost) }} TL
                            @elseif ($entry->decision === 'rejected')
                                Reddedildi
                            @else
                                Onay bekliyor
                            @endif
                        </td>
                        <td>
                            @if ($canDecide && $entry->decision === null)
                                <form method="post" action="{{ route('stock.supplier_returns.decide', [$company, $warehouse, $purchase, $entry->id]) }}">
                                    @csrf
                                    <label class="form-label" for="decision-{{ $entry->id }}">Karar notu (ret için zorunlu)</label>
                                    <input class="form-control form-control-sm mb-2" id="decision-{{ $entry->id }}" name="decision_reason" maxlength="500">
                                    <button class="btn btn-sm btn-outline-primary" name="decision" value="approved">Onayla</button>
                                    <button class="btn btn-sm btn-outline-secondary" name="decision" value="rejected">Reddet</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">İade kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($returns->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $returns->previousPageUrl() }}">Önceki</a> @endif
    @if ($returns->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $returns->nextPageUrl() }}">Sonraki</a> @endif
@endsection
