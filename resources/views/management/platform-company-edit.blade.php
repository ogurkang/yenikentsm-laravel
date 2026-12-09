@extends('management.layout')
@section('title', 'Firma bilgilerini düzenle')

@section('content')
    <a href="{{ route('companies.index') }}">‹ Firmalara dön</a>
    <div class="card mt-3" style="max-width: 42rem">
        <div class="card-body">
            <h1 class="h4 mb-3">Firma ve yönetici bilgilerini düzenle</h1>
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
                    <label class="form-label" for="admin_name">Firma yöneticisi adı</label>
                    <input class="form-control" id="admin_name" name="admin_name" value="{{ old('admin_name', $company->owner_name) }}" required>
                </div>
                <div class="col-12">
                    <label class="form-label" for="admin_phone">Yönetici telefonu</label>
                    <input class="form-control" id="admin_phone" name="admin_phone" type="tel" value="{{ old('admin_phone', $company->owner_phone) }}" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="admin_password">Yeni parola</label>
                    <input class="form-control" id="admin_password" name="admin_password" type="password" minlength="8">
                    <small class="text-body-secondary">Değiştirmeyeceksen boş bırak.</small>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="admin_password_confirmation">Yeni parola tekrarı</label>
                    <input class="form-control" id="admin_password_confirmation" name="admin_password_confirmation" type="password" minlength="8">
                </div>
                <div class="col-12"><button class="btn btn-primary">Bilgileri kaydet</button></div>
            </form>
        </div>
    </div>
@endsection
