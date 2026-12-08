@extends('management.layout')
@section('title', 'Depo sayımları')

@section('content')
    <a href="{{ route('stock.show', [$company, $warehouse]) }}">Stok hareketlerine dön</a>
    <h1 class="h3 my-3">{{ $name }} · Depo sayımları</h1>
    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    @if ($errors->any() || $errors->decision->any())
        <ul class="alert alert-danger" role="alert">
            @foreach (array_merge($errors->all(), $errors->decision->all()) as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif
    <form class="row g-3 mb-4" method="post" action="{{ route('stock.counts.store', [$company, $warehouse]) }}">
        @csrf
        <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
        <div class="col-sm-6 col-lg-3">
            <label class="form-label" for="count-product">Ürün Sıra No</label>
            <input class="form-control" id="count-product" name="product_id" type="number" min="1" value="{{ old('product_id') }}" required>
        </div>
        <div class="col-sm-6 col-lg-3">
            <label class="form-label" for="count-quantity">Sayılan adet</label>
            <input class="form-control" id="count-quantity" name="counted_quantity" type="number" min="0" max="1000000000" value="{{ old('counted_quantity') }}" required>
        </div>
        <div class="col-lg-6">
            <label class="form-label" for="count-reason">Fark varsa gerekçesi</label>
            <input class="form-control" id="count-reason" name="reason" maxlength="500" value="{{ old('reason') }}">
        </div>
        <div class="col-12"><button class="btn btn-primary" type="submit">Sayımı kaydet</button></div>
    </form>

    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th scope="col">Sıra No</th><th scope="col">Ürün</th><th scope="col">Sistem adedi</th>
                    <th scope="col">Sayılan</th><th scope="col">Fark</th><th scope="col">Durum</th><th scope="col">Karar</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($counts as $count)
                    @php($difference = $count->counted_quantity - $count->expected_quantity)
                    <tr>
                        <td>
                            {{ $count->id }}
                            <details>
                                <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                                <div>{{ $count->counter_name }} · {{ \Illuminate\Support\Carbon::parse($count->counted_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @if ($count->reason) <div>{{ $count->reason }}</div> @endif
                                @if ($count->reviewer_name)
                                    <div>{{ $count->reviewer_name }} · {{ \Illuminate\Support\Carbon::parse($count->decided_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @endif
                                @if ($count->decision_reason) <div>{{ $count->decision_reason }}</div> @endif
                            </details>
                        </td>
                        <td>{{ $count->product_name }}</td><td>{{ $count->expected_quantity }}</td>
                        <td>{{ $count->counted_quantity }}</td><td>{{ $difference > 0 ? '+' : '' }}{{ $difference }}</td>
                        <td>
                            @if ($difference === 0)
                                Fark yok
                            @elseif ($count->decision === 'approved')
                                Onaylandı · {{ str_replace('.', ',', (string) $count->adjustment_cost) }} TL
                            @elseif ($count->decision === 'rejected')
                                Reddedildi
                            @else
                                Onay bekliyor
                            @endif
                        </td>
                        <td>
                            @if ($difference !== 0 && $count->decision === null)
                                <form method="post" action="{{ route('stock.counts.decide', [$company, $warehouse, $count->id]) }}">
                                    @csrf
                                    @if ($difference > 0)
                                        <label class="form-label" for="count-cost-{{ $count->id }}">Onay için birim maliyet (TL)</label>
                                        <input class="form-control form-control-sm mb-2" id="count-cost-{{ $count->id }}" name="unit_cost" inputmode="decimal" maxlength="13">
                                    @endif
                                    <label class="form-label" for="count-note-{{ $count->id }}">Karar notu (ret için zorunlu)</label>
                                    <input class="form-control form-control-sm mb-2" id="count-note-{{ $count->id }}" name="decision_reason" maxlength="500">
                                    <button class="btn btn-sm btn-outline-primary" name="decision" value="approved">Onayla</button>
                                    <button class="btn btn-sm btn-outline-secondary" name="decision" value="rejected">Reddet</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7">Henüz depo sayımı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($counts->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $counts->previousPageUrl() }}">Önceki</a> @endif
    @if ($counts->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $counts->nextPageUrl() }}">Sonraki</a> @endif
@endsection
