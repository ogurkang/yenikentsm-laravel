@extends('management.layout')
@section('title', $entry ? 'Adres düzenle' : 'Adres ekle')

@section('content')
    <a href="{{ route('customers.addresses.index', [$company, $customer]) }}">Adreslere dön</a>
    <h1 class="h3 my-3">{{ $entry ? 'Adres düzenle' : 'Adres ekle' }}</h1>
    <p>{{ $record->name }}</p>
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <form class="row g-3" method="post" action="{{ $entry ? route('customers.addresses.update', [$company, $customer, $entry->id]) : route('customers.addresses.store', [$company, $customer]) }}">
        @csrf
        @if ($entry) @method('PATCH') @endif
        @foreach (['label' => ['Adres adı', 80, true], 'province' => ['İl', 80, true], 'district' => ['İlçe', 80, true], 'delivery_region' => ['Dağıtım bölgesi', 100, false], 'neighborhood' => ['Mahalle', 120, false], 'street' => ['Cadde veya sokak', 160, false], 'building' => ['Bina no', 30, false], 'unit' => ['Daire no', 30, false]] as $field => [$label, $limit, $required])
            <div class="col-md-6">
                <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                <input class="form-control" id="{{ $field }}" name="{{ $field }}" value="{{ old($field, $entry?->{$field}) }}" maxlength="{{ $limit }}" @required($required)>
            </div>
        @endforeach
        @foreach (['latitude' => ['Enlem', 90], 'longitude' => ['Boylam', 180]] as $field => [$label, $max])
            <div class="col-md-6">
                <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                <input class="form-control" id="{{ $field }}" name="{{ $field }}" type="number" step="0.000001" min="{{ -$max }}" max="{{ $max }}" value="{{ old($field, $entry?->{$field}) }}">
            </div>
        @endforeach
        @foreach (['directions' => 'Adres tarifi', 'delivery_note' => 'Teslimat notu'] as $field => $label)
            <div class="col-12">
                <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                <textarea class="form-control" id="{{ $field }}" name="{{ $field }}" rows="2" maxlength="2000">{{ old($field, $entry?->{$field}) }}</textarea>
            </div>
        @endforeach
        <div class="col-12"><button class="btn btn-primary">Kaydet</button></div>
    </form>
@endsection
