@extends('management.layout')
@section('title', 'Oturum aç')

@section('content')
    <div class="card mx-auto" style="max-width: 28rem">
        <div class="card-body p-4">
            <h1 class="h4 mb-4">Oturum aç</h1>
            <form action="{{ route('login.store') }}" method="post">
                @csrf
                @if ($errors->any())
                    <p class="alert alert-danger" role="alert">{{ $errors->first() }}</p>
                @endif
                <label class="form-label" for="phone">Telefon numarası</label>
                <input class="form-control mb-3" id="phone" name="phone" type="tel" autocomplete="username" value="{{ old('phone') }}" required>
                <label class="form-label" for="password">Parola</label>
                <input class="form-control mb-4" id="password" name="password" type="password" autocomplete="current-password" required>
                <button class="btn btn-primary w-100">Giriş yap</button>
            </form>
        </div>
    </div>
@endsection
