@extends('management.layout')
@section('title', 'Giderler')

@section('content')
    <a href="{{ route('management.dashboard', $company) }}">Yönetim ekranına dön</a>
    <h1 class="h3 my-3">Giderler</h1>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif

    @if ($canCreateCategory)
        <details class="mb-3" @if ($errors->has('name')) open @endif>
            <summary>Gider türü ekle</summary>
            <form class="row g-2 align-items-end mt-1" method="post" action="{{ route('expenses.categories.store', $company) }}">
                @csrf
                <label class="col-sm-6 form-label mb-0">Tür adı
                    <input class="form-control" name="name" maxlength="120" value="{{ old('name') }}" required>
                </label>
                <div class="col-auto"><button class="btn btn-outline-primary">Türü kaydet</button></div>
            </form>
        </details>
    @endif
    @if ($canRecord)
        @if ($categories->isNotEmpty())
            <form class="row g-3 my-3" method="post" enctype="multipart/form-data" action="{{ route('expenses.store', $company) }}">
                @csrf
                <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
                <label class="col-md-3 form-label">Gider türü
                    <select class="form-select" name="category_id" required>
                        <option value="">Tür seçin</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected((string) old('category_id') === (string) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="col-md-3 form-label">Gider tarihi
                    <input class="form-control" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" name="expense_date" value="{{ old('expense_date', now('Europe/Istanbul')->format('d.m.Y')) }}" required>
                </label>
                <label class="col-md-3 form-label">Tutar (TL)
                    <input class="form-control" name="amount" inputmode="decimal" maxlength="13" value="{{ old('amount') }}" required>
                </label>
                <label class="col-md-3 form-label">Açıklama
                    <input class="form-control" name="description" maxlength="500" value="{{ old('description') }}" required>
                </label>
                <label class="col-md-6 form-label">Belge (isteğe bağlı, PDF/JPEG/PNG, en çok 5 MB)
                    <input class="form-control" type="file" name="document" accept=".pdf,.jpg,.jpeg,.png">
                </label>
                <div class="col-12"><button class="btn btn-primary">Gideri kaydet</button></div>
            </form>
        @else
            <p>Gider kaydetmek için önce bir gider türü tanımlayın.</p>
        @endif
    @endif
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">Tür</th><th scope="col">Açıklama</th><th scope="col">Tutar (TL)</th><th scope="col">Kalan (TL)</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td>{{ $entry->id }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($entry->expense_date)->format('d.m.Y') }}</td>
                        <td>{{ $entry->category_name }}</td>
                        <td><a href="{{ route('expenses.show', [$company, $entry->id]) }}">{{ $entry->description }}</a></td>
                        @foreach ([$entry->amount_cents, $entry->amount_cents - $entry->paid_cents] as $cents)
                            <td>{{ str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)) }}</td>
                        @endforeach
                        <td><a href="{{ route('expenses.show', [$company, $entry->id]) }}#gider-gecmisi" aria-label="Gider işlem geçmişi">&#128339;</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7">Gider kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($entries->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a> @endif
    @if ($entries->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a> @endif
@endsection
