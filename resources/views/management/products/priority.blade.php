@extends('management.layout')
@section('title', 'Fiyat önceliği')

@section('content')
    <a href="{{ route('products.index', $company) }}">Ürünlere dön</a>
    <h1 class="h3 my-3">Firma fiyat önceliği</h1>
    <p>Sıralamayı en yüksek öncelikten başlayarak belirleyin. Sipariş ekranında otomatik fiyat seçimi henüz devrede değil.</p>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <form method="post" action="{{ route('products.priority.store', $company) }}" class="row g-3">
        @csrf
        @foreach ($priority as $index => $key)
            <div class="col-md-6">
                <label class="form-label" for="rank-{{ $index }}">{{ $index + 1 }}. öncelik</label>
                <select class="form-select" id="rank-{{ $index }}" name="priority[]" required>
                    @foreach ($sources as $value => $label)
                        <option value="{{ $value }}" @selected(old('priority.'.$index, $key) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        <div class="col-12"><button class="btn btn-primary">Sıralamayı kaydet</button></div>
    </form>
@endsection
