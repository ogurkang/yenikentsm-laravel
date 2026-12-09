@extends('management.layout')
@section('title', 'Firmalar')

@section('content')
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <h1 class="h3 mb-1">Firmalar</h1>
            <p class="text-body-secondary mb-0">Kayıtlı firmalar ve firma yöneticileri</p>
        </div>
        @if ($isPlatformAdmin)
            <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#company-create-modal">+ Firma ekle</button>
        @endif
    </div>
    @if (session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($isPlatformAdmin)
        <div class="modal fade" id="company-create-modal" tabindex="-1" aria-labelledby="company-create-modal-title" aria-hidden="true" @if ($errors->any()) data-open="true" @endif>
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title h5" id="company-create-modal-title">Yeni firma ve firma yöneticisi</h2>
                        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Kapat"></button>
                    </div>
                    <div class="modal-body">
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
                    <div class="col-12 d-flex justify-content-end gap-2">
                        <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Vazgeç</button>
                        <button class="btn btn-primary">Firmayı oluştur</button>
                    </div>
                </form>
                    </div>
                </div>
            </div>
        </div>
    @endif
    <div class="card">
        <div class="card-header"><strong>Kayıtlı firmalar</strong></div>
        <div class="list-group list-group-flush">
        @forelse ($companies as $company)
            <div class="list-group-item company-list-row">
                <a class="company-list-main" href="{{ route('management.dashboard', $company->id) }}">
                    <strong>{{ $company->name }}</strong>
                    @if ($isPlatformAdmin && $company->owner_name)
                        <span class="d-block text-body-secondary">Yönetici: {{ $company->owner_name }} · {{ $company->owner_phone }}</span>
                    @endif
                </a>
                @if ($isPlatformAdmin)
                    <div class="d-flex align-items-center gap-2">
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('companies.edit', $company->id) }}" title="Firma bilgilerini düzenle" aria-label="{{ $company->name }} firmasını düzenle">✎</a>
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('management.history', $company->id) }}" title="Firma işlem geçmişi" aria-label="{{ $company->name }} firmasının işlem geçmişi">→</a>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-body-secondary p-3 mb-0">Henüz kayıtlı firma bulunmuyor.</p>
        @endforelse
        </div>
    </div>
    @if (method_exists($companies, 'previousPageUrl') && $companies->previousPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $companies->previousPageUrl() }}">Önceki</a>
    @endif
    @if (method_exists($companies, 'nextPageUrl') && $companies->nextPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $companies->nextPageUrl() }}">Sonraki</a>
    @endif
@endsection
