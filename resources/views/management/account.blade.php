@extends('management.layout')
@section('title', 'Ana yönetici hesabı')

@section('content')
    <div class="card" style="max-width: 42rem">
        <div class="card-body">
            <h1 class="h4 mb-3">Ana yönetici hesabı</h1>
            @if (session('status'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
            @endif
            <form action="{{ route('platform.account.update') }}" method="post" class="row g-3">
                @csrf
                @method('PUT')
                <div class="col-12">
                    <label class="form-label" for="name">Ad soyad</label>
                    <input class="form-control" id="name" name="name" value="{{ old('name', $user->name) }}" required>
                </div>
                <div class="col-12">
                    <label class="form-label" for="phone">Telefon numarası</label>
                    <input class="form-control" id="phone" name="phone" type="tel" value="{{ old('phone', $user->phone) }}" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password">Yeni parola</label>
                    <input class="form-control" id="password" name="password" type="password" minlength="8">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password_confirmation">Yeni parola tekrarı</label>
                    <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" minlength="8">
                </div>
                <div class="col-12"><button class="btn btn-primary">Bilgilerimi kaydet</button></div>
            </form>
        </div>
    </div>
@endsection
