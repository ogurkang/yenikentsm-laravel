@extends('management.layout')
@section('title', $entry ? 'Tedarikçi düzenle' : 'Tedarikçi ekle')

@section('content')
    <a href="{{ route('suppliers.index', $company) }}">Tedarikçilere dön</a>
    <h1 class="h3 my-3">{{ $entry ? 'Tedarikçi düzenle' : 'Tedarikçi ekle' }}</h1>
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <form class="row g-3" method="post" action="{{ $entry ? route('suppliers.update', [$company, $entry->id]) : route('suppliers.store', $company) }}">
        @csrf
        @if ($entry) @method('PATCH') @endif
        <div class="col-md-6">
            <label class="form-label" for="name">Ad veya unvan</label>
            <input class="form-control" id="name" name="name" maxlength="255" value="{{ old('name', $entry?->name) }}" required>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="phone">Telefon</label>
            <input class="form-control" id="phone" name="phone" type="tel" maxlength="25" value="{{ old('phone', $entry?->phone) }}">
        </div>
        <div class="col-md-6">
            <label class="form-label" for="payment-term">Vade (gün)</label>
            <input class="form-control" id="payment-term" name="payment_term_days" type="number" min="0" max="65535" value="{{ old('payment_term_days', $entry?->payment_term_days) }}">
        </div>
        <div class="col-12">
            <label class="form-label" for="notes">Not</label>
            <textarea class="form-control" id="notes" name="notes" rows="3" maxlength="4000">{{ old('notes', $entry?->notes) }}</textarea>
        </div>
        <div class="col-12">
            <input type="hidden" name="active" value="0">
            <label><input class="form-check-input" type="checkbox" name="active" value="1" @checked(old('active', $entry?->active ?? true))> Etkin</label>
        </div>
        <div class="col-12"><button class="btn btn-primary">Kaydet</button></div>
    </form>
@endsection
