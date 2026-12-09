@extends('management.layout')
@section('title', 'Firmalar')

@section('content')
    <h1 class="h3 mb-3">Firmalar</h1>
    @if (session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($isPlatformAdmin)
        <div class="card mb-4">
            <div class="card-body">
                <h2 class="h5">Yeni firma ve firma yöneticisi</h2>
                <p class="text-body-secondary">Firma oluştururken o firmaya ait ilk yönetici hesabını da oluşturun.</p>
                <form action="{{ route('companies.store') }}" method="post" class="row g-3">
                    @csrf
                    @foreach (['company_name' => 'Firma adı', 'admin_name' => 'Firma yöneticisi adı', 'admin_phone' => 'Yönetici telefonu'] as $field => $label)
                        <div class="col-md-4">
                            <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                            <input class="form-control" id="{{ $field }}" name="{{ $field }}" type="{{ $field === 'admin_phone' ? 'tel' : 'text' }}" value="{{ old($field) }}" required>
                        </div>
                    @endforeach
                    <div class="col-md-6">
                        <label class="form-label" for="admin_password">Yönetici parolası</label>
                        <input class="form-control" id="admin_password" name="admin_password" type="password" minlength="8" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="admin_password_confirmation">Yönetici parolası tekrarı</label>
                        <input class="form-control" id="admin_password_confirmation" name="admin_password_confirmation" type="password" minlength="8" required>
                    </div>
                    @if ($errors->any())
                        <div class="col-12 alert alert-danger" role="alert">{{ $errors->first() }}</div>
                    @endif
                    <div class="col-12"><button class="btn btn-primary">Firmayı oluştur</button></div>
                </form>
            </div>
        </div>
    @endif
    <div class="list-group mb-3">
        @forelse ($companies as $company)
            <a class="list-group-item list-group-item-action" href="{{ route('management.dashboard', $company->id) }}">
                <strong>{{ $company->name }}</strong>
                @if ($isPlatformAdmin && $company->owner_name)
                    <span class="d-block text-body-secondary">Yönetici: {{ $company->owner_name }} · {{ $company->owner_phone }}</span>
                @endif
            </a>
        @empty
            <p class="text-body-secondary">Etkin firma üyeliğiniz bulunmuyor.</p>
        @endforelse
    </div>
    @if (method_exists($companies, 'previousPageUrl') && $companies->previousPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $companies->previousPageUrl() }}">Önceki</a>
    @endif
    @if (method_exists($companies, 'nextPageUrl') && $companies->nextPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $companies->nextPageUrl() }}">Sonraki</a>
    @endif
@endsection
