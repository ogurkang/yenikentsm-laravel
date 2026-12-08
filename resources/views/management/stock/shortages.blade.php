@extends('management.layout')
@section('title', 'Eksi stok talepleri')

@section('content')
    <a href="{{ route('stock.index', $company) }}">Depolara dön</a>
    <h1 class="h3 my-3">Eksi stok talepleri</h1>
    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    @error('shortage')
        <p class="alert alert-danger" role="alert">{{ $message }}</p>
    @enderror
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr><th scope="col">Sıra No</th><th scope="col">Depo ve ürün</th><th scope="col">Adet</th><th scope="col">Durum</th><th scope="col">İşlem</th></tr>
            </thead>
            <tbody>
                @forelse ($shortages as $shortage)
                    <tr>
                        <td>
                            {{ $shortage->id }}
                            <details>
                                <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                                <div>{{ $shortage->requester_name }} · {{ \Illuminate\Support\Carbon::parse($shortage->requested_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                <div>{{ $shortage->reason }}</div>
                                @if ($shortage->decided_at)
                                    <div>Karar: {{ $shortage->reviewer_name }} · {{ \Illuminate\Support\Carbon::parse($shortage->decided_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @endif
                                @if ($shortage->movement_id)
                                    <div>Kesinleştiren: {{ $shortage->settler_name }}</div>
                                @endif
                            </details>
                        </td>
                        <td>
                            <a href="{{ route('stock.show', [$company, $shortage->warehouse_id]) }}">{{ $shortage->warehouse_name }}</a>
                            <div>{{ $shortage->product_name }}</div>
                        </td>
                        <td>{{ $shortage->quantity }}</td>
                        <td>
                            @if ($shortage->movement_id)
                                Kesinleşti · {{ str_replace('.', ',', (string) $shortage->settled_cost) }} TL
                            @elseif ($shortage->decision === 'approved')
                                Onaylandı, FIFO maliyeti bekliyor
                            @elseif ($shortage->decision === 'rejected')
                                Reddedildi
                            @else
                                Onay bekliyor
                            @endif
                        </td>
                        <td>
                            @if ($shortage->decision === null)
                                <form method="post" action="{{ route('stock.shortages.decide', [$company, $shortage->id]) }}">
                                    @csrf
                                    <button class="btn btn-sm btn-outline-primary" name="decision" value="approved">Onayla</button>
                                    <button class="btn btn-sm btn-outline-secondary" name="decision" value="rejected">Reddet</button>
                                </form>
                            @elseif ($shortage->decision === 'approved' && ! $shortage->movement_id)
                                <form method="post" action="{{ route('stock.shortages.settle', [$company, $shortage->id]) }}">
                                    @csrf
                                    <button class="btn btn-sm btn-outline-primary">Maliyeti kesinleştir</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">Henüz eksi stok talebi yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($shortages->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $shortages->previousPageUrl() }}">Önceki</a> @endif
    @if ($shortages->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $shortages->nextPageUrl() }}">Sonraki</a> @endif
@endsection
