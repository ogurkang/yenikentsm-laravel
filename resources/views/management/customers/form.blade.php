@extends('management.layout')
@section('title', $customer ? 'Müşteri düzenle' : 'Müşteri ekle')

@section('content')
    <a href="{{ route('customers.index', $company) }}">Müşterilere dön</a>
    <h1 class="h3 my-3">{{ $customer ? 'Müşteri düzenle' : 'Müşteri ekle' }}</h1>
    @if ($errors->any())
        <ul class="alert alert-danger list-unstyled" role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
    <form action="{{ $customer ? route('customers.update', [$company, $customer->id]) : route('customers.store', $company) }}" method="post" class="row g-3">
        @csrf
        @if ($customer)
            @method('PATCH')
        @endif
        <div class="col-md-6">
            <label class="form-label" for="type">Müşteri türü</label>
            <select class="form-select" id="type" name="type" required>
                <option value="individual" @selected(old('type', $customer?->type) !== 'corporate')>Bireysel</option>
                <option value="corporate" @selected(old('type', $customer?->type) === 'corporate')>Kurumsal</option>
            </select>
        </div>
        @foreach (['name' => ['Ad veya unvan', 255], 'phone' => ['Telefon', 25], 'group_name' => ['Müşteri grubu', 100]] as $field => [$label, $length])
            <div class="col-md-6">
                <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                <input class="form-control" id="{{ $field }}" name="{{ $field }}" type="{{ $field === 'phone' ? 'tel' : 'text' }}" value="{{ old($field, $customer?->{$field}) }}" maxlength="{{ $length }}" @required($field === 'name')>
            </div>
        @endforeach
        <div class="col-12">
            <label class="form-label" for="notes">Not</label>
            <textarea class="form-control" id="notes" name="notes" maxlength="4000" rows="3">{{ old('notes', $customer?->notes) }}</textarea>
        </div>
        <div class="col-12">
            <input type="hidden" name="active" value="0">
            <label class="form-check-label"><input class="form-check-input" type="checkbox" name="active" value="1" @checked(old('active', $customer?->active ?? true))> Etkin</label>
        </div>
        <div class="col-12"><button class="btn btn-primary">Kaydet</button></div>
    </form>
@endsection
