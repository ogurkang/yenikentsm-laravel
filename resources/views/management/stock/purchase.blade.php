@extends('management.layout')
@section('title', 'Mal alımı')

@section('content')
    <a href="{{ route('stock.purchases.index', [$company, $warehouse]) }}">Mal alımlarına dön</a>
    <h1 class="h3 my-3">Mal alımı · {{ $document->document_number }}</h1>
    <a class="btn btn-outline-secondary mb-3" href="{{ route('stock.supplier_returns.index', [$company, $warehouse, $document->id]) }}">Tedarikçi iadeleri</a>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    <dl>
        <dt>Tedarikçi</dt><dd>{{ $document->supplier_name }}</dd>
        <dt>Belge tarihi</dt><dd>{{ \Illuminate\Support\Carbon::parse($document->document_date)->format('d.m.Y') }}</dd>
        @if ($document->due_date) <dt>Vade tarihi</dt><dd>{{ \Illuminate\Support\Carbon::parse($document->due_date)->format('d.m.Y') }}</dd> @endif
    </dl>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Ürün</th><th scope="col">Adet</th><th scope="col">Birim fiyat</th><th scope="col">Birim iskonto</th><th scope="col">Birim ek maliyet</th><th scope="col">KDV (%)</th><th scope="col">FIFO giriş maliyeti (TL)</th></tr></thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr>
                        <td>{{ $line->name }}</td><td>{{ $line->quantity }}</td>
                        @foreach ([$line->unit_price, $line->unit_discount, $line->unit_extra_cost, $line->vat_rate, $line->cost] as $value)
                            <td>{{ str_replace('.', ',', (string) $value) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <section id="islem-gecmisi">
        <h2 class="h5">İşlem geçmişi</h2>
        <p>{{ $document->actor_name }} · {{ \Illuminate\Support\Carbon::parse($document->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</p>
    </section>
@endsection
