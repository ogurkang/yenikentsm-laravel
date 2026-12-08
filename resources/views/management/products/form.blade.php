@extends('management.layout')
@section('title', $entry ? 'Ürün düzenle' : 'Ürün ekle')

@section('content')
    <a href="{{ route('products.index', $company) }}">Ürünlere dön</a>
    <h1 class="h3 my-3">{{ $entry ? 'Ürün düzenle' : 'Ürün ekle' }}</h1>
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <form class="row g-3" method="post" action="{{ $entry ? route('products.update', [$company, $entry->id]) : route('products.store', $company) }}">
        @csrf
        @if ($entry) @method('PATCH') @endif
        @if ($suppliers->isEmpty())
            <p class="col-12" role="status">Ürün eklemek için önce etkin bir tedarikçi oluştur. <a href="{{ route('suppliers.index', $company) }}">Tedarikçilere git</a></p>
        @endif
        <div class="col-md-6">
            <label class="form-label" for="supplier_id">Tedarikçi</label>
            <select class="form-select" id="supplier_id" name="supplier_id" required>
                <option value="">Seç</option>
                @foreach ($suppliers as $supplier)
                    <option value="{{ $supplier->id }}" @selected((string) old('supplier_id', $entry?->supplier_id) === (string) $supplier->id)>{{ $supplier->name }}{{ $supplier->active ? '' : ' (pasif)' }}</option>
                @endforeach
            </select>
        </div>
        @foreach (['name' => ['Ürün adı', 255], 'brand' => ['Marka', 100], 'category' => ['Kategori', 100], 'subcategory' => ['Alt kategori', 100], 'packaging' => ['Ambalaj', 80]] as $field => [$label, $length])
            <div class="col-md-6">
                <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                <input class="form-control" id="{{ $field }}" name="{{ $field }}" maxlength="{{ $length }}" value="{{ old($field, $entry?->{$field}) }}" @required($field === 'name')>
            </div>
        @endforeach
        @foreach (['volume_liters' => ['Hacim (litre)', '0.001', '0.001', '9999999.999', null, false], 'weight_kg' => ['Ağırlık (kg)', '0.001', '0.001', '9999999.999', null, false], 'units_per_pack' => ['Paket içi adet', '1', '1', '1000000', 1, true], 'vat_rate' => ['KDV oranı (%)', '0.01', '0', '100', null, true]] as $field => [$label, $step, $min, $max, $default, $required])
            <div class="col-md-4">
                <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                <input class="form-control" id="{{ $field }}" name="{{ $field }}" type="number" step="{{ $step }}" min="{{ $min }}" max="{{ $max }}" value="{{ old($field, $entry?->{$field} ?? $default) }}" @required($required)>
            </div>
        @endforeach
        <div class="col-12">
            <label class="form-label" for="description">Açıklama</label>
            <textarea class="form-control" id="description" name="description" rows="3" maxlength="4000">{{ old('description', $entry?->description) }}</textarea>
        </div>
        @foreach (['active' => ['Etkin', true], 'store_visible' => ['Mağazada göster', false]] as $field => [$label, $default])
            <div class="col-12">
                <input type="hidden" name="{{ $field }}" value="0">
                <label><input class="form-check-input" type="checkbox" name="{{ $field }}" value="1" @checked(old($field, $entry?->{$field} ?? $default))> {{ $label }}</label>
            </div>
        @endforeach
        <div class="col-12"><button class="btn btn-primary" @disabled($suppliers->isEmpty())>Kaydet</button></div>
    </form>
@endsection
