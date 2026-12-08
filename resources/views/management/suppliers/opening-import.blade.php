@extends('management.layout')
@section('title', $label.' açılış aktarımı')

@section('content')
    <a href="{{ route($module.'.index', $company) }}">{{ $module === 'customers' ? 'Müşterilere dön' : 'Tedarikçilere dön' }}</a>
    <h1 class="h3 my-3">{{ $label }} açılış bakiyesi aktarımı</h1>
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    <p><a href="{{ route($module.'.openings.template', $company) }}">Excel'de açılabilen CSV şablonunu indir</a></p>
    <p>Yön sütununa <strong>Borç</strong> veya <strong>Alacak</strong> yazın. XLSX kullanıyorsanız tarih sütununu metin olarak biçimlendirin ve tarihi <strong>GG/AA/YYYY</strong> veya <strong>GG.AA.YYYY</strong> biçiminde girin. Dosya başına en çok 100 kayıt yüklenebilir.</p>
    <form class="mb-4" action="{{ route($module.'.openings.preview', $company) }}" method="post" enctype="multipart/form-data">
        @csrf
        <label class="form-label">Excel veya CSV dosyası
            <input class="form-control" type="file" name="file" accept=".xlsx,.csv" required>
        </label>
        <button class="btn btn-outline-primary align-baseline">Önizle</button>
    </form>
    @if ($preview !== null)
        <h2 class="h5">Önizleme</h2>
        <p>{{ $rows->total() }} satır · {{ $preview['errors'] }} hatalı</p>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th scope="col">Sıra No</th><th scope="col">{{ $label }} No</th><th scope="col">Yön</th><th scope="col">Tutar (TL)</th><th scope="col">Tarih</th><th scope="col">Gerekçe</th><th scope="col">Durum</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td>{{ $row['line'] }}</td>
                            @foreach (['record', 'side', 'amount', 'date', 'reason'] as $column)
                                <td>{{ $row[$column] ?? '—' }}</td>
                            @endforeach
                            <td>{{ $row['error'] ?: 'Hazır' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($rows->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $rows->previousPageUrl() }}">Önceki</a> @endif
        @if ($rows->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $rows->nextPageUrl() }}">Sonraki</a> @endif
        @if ($preview['errors'] === 0)
            <form class="mt-3" action="{{ route($module.'.openings.commit', $company) }}" method="post">
                @csrf
                <input type="hidden" name="token" value="{{ $preview['token'] }}">
                <button class="btn btn-primary">Aktarımı onayla</button>
            </form>
        @endif
    @endif
@endsection
