<div class="row g-3 mb-4">
    @foreach ($modules as [$module, $label, $description])
        <div class="col-12 col-sm-6 col-xl-4">
            <a class="card market-module card-body h-100 mb-0" href="{{ route($module.'.index', $company) }}">
                <div class="d-flex gap-2 justify-content-between align-items-center">
                    <h2 class="h6 mb-0">{{ $label }}</h2>
                    <span class="market-module-arrow" aria-hidden="true">→</span>
                </div>
                <p class="small text-body-secondary mb-0 mt-2">{{ $description }}</p>
            </a>
        </div>
    @endforeach
</div>

<section class="card market-settings" aria-labelledby="company-settings-heading">
    <div class="card-header">
        <h2 class="card-title" id="company-settings-heading">Firma bilgileri</h2>
    </div>
    <div class="card-body">
        <form action="{{ route('management.rename', $company) }}" method="post">
            @csrf
            @method('PATCH')
            <label class="form-label" for="company-name">Firma adı</label>
            <input class="form-control mb-3" id="company-name" name="name" value="{{ old('name', $companyName) }}" maxlength="255" required>
            @error('name') <p class="text-danger">{{ $message }}</p> @enderror
            <button class="btn btn-primary">Firma adını kaydet</button>
        </form>
    </div>
</section>
