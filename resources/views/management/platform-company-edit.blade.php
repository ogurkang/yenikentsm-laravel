@extends('management.layout')
@section('title', 'Firma bilgilerini düzenle')

@section('content')
    <a href="{{ route('companies.index') }}">‹ Firmalara dön</a>
    <div class="card mt-3" style="max-width: 42rem">
        <div class="card-body">
            <h1 class="h4 mb-3">Firma bilgilerini düzenle</h1>
            @if ($errors->any())
                <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
            @endif
            <form action="{{ route('companies.update', $company->id) }}" method="post" class="row g-3">
                @csrf
                @method('PUT')
                <div class="col-12">
                    <label class="form-label" for="name">Firma adı</label>
                    <input class="form-control" id="name" name="name" value="{{ old('name', $company->name) }}" required>
                </div>
                <div class="col-12">
                    <label class="form-label">Firma yöneticisi</label>
                    <div class="form-control-plaintext">{{ $company->owner_name ?: 'Atanmamış' }} @if ($company->owner_phone) · {{ $company->owner_phone }} @endif</div>
                </div>
                <div class="col-12"><button class="btn btn-primary">Bilgileri kaydet</button></div>
            </form>
        </div>
    </div>
@endsection
