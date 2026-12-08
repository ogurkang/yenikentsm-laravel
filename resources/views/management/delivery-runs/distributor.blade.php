@extends('management.layout')
@section('title', 'Dağıtıcı seferlerim')
@section('content')
    <h1 class="h3 mb-3">Dağıtıcı seferlerim</h1>
    @if (session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="alert alert-danger">@foreach ($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>@endif
    @forelse ($runs as $run)
        <section class="card mb-3"><div class="card-body"><h2 class="h5">{{ $run->title }} · {{ $run->service_date }}</h2><p class="text-muted">Araç: {{ $run->plate }} · {{ $run->start_time ?? 'Saat yok' }}{{ $run->end_time ? '–'.$run->end_time : '' }}</p>
        @forelse ($orders->where('delivery_run_id', $run->id) as $order)
            <div class="border-top py-3"><strong>#{{ $order->id }} — {{ $order->name }}</strong><span class="badge text-bg-secondary ms-2">{{ ['planned' => 'Planlandı', 'out_for_delivery' => 'Teslimatta', 'failed' => 'Teslim edilemedi'][$order->delivery_status] ?? $order->delivery_status }}</span>@if ($order->delivery_failure_reason)<div class="small text-danger">Neden: {{ $order->delivery_failure_reason }}</div>@endif
                <form class="row g-2 mt-1" method="post" action="{{ route('delivery_runs.distributor.order.update', [$company, $order->id]) }}">@csrf
                    <div class="col-md-4"><select class="form-select" name="delivery_status" aria-label="Teslimat durumu"><option value="out_for_delivery">Teslimata çıktı</option><option value="failed">Teslim edilemedi</option></select></div>
                    <div class="col-md-5"><input class="form-control" name="delivery_failure_reason" placeholder="Teslim edilemediyse nedeni"></div><div class="col-md-3"><button class="btn btn-outline-primary w-100">Durumu kaydet</button></div>
                </form>
            </div>
        @empty <p class="mb-0">Bu seferde sipariş yok.</p>@endforelse</div></section>
    @empty <div class="alert alert-info">Atanmış sefer yok.</div>@endforelse
@endsection