@extends('management.layout')
@section('title', (match ($module) { 'products' => 'Ürün aktarımı', 'suppliers' => 'Tedarikçi aktarımı', default => 'Müşteri aktarımı' }))

@section('content')
    <a href="{{ route($module.'.index', $company) }}">{{ match ($module) { 'products' => 'Ürünlere dön', 'suppliers' => 'Tedarikçilere dön', default => 'Müşterilere dön' } }}</a>
    <h1 class="h3 my-3">{{ match ($module) { 'products' => 'Ürün aktarımı', 'suppliers' => 'Tedarikçi aktarımı', default => 'Müşteri aktarımı' } }}</h1>
    <p>
        <a href="{{ route($module.'.import.template', $company) }}">Ekleme şablonunu indir</a>
        <span class="mx-2">·</span>
        <a href="{{ route($module.'.import.template', ['company' => $company, 'mode' => 'update']) }}">Güncelleme şablonunu indir</a>
    </p>
    <p>Şablonu Excel’de doldurup XLSX veya UTF-8 CSV olarak kaydedin. XLSX dosyası tek çalışma sayfalı olmalı ve formül içermemelidir. @if ($module === 'customers') Tür alanında Bireysel veya Kurumsal yazın. @endif @if ($module === 'products') Tedarikçi Sıra No alanına Tedarikçiler listesindeki numarayı yazın. @endif Dosya en fazla 100 kayıt içerebilir.</p>
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <form action="{{ route($module.'.import.preview', $company) }}" method="post" enctype="multipart/form-data" class="mb-4">
        @csrf
        <label class="form-label" for="import-mode">İşlem</label>
        <select class="form-select mb-2" id="import-mode" name="mode">
            <option value="create">Yeni kayıt ekle</option>
            <option value="update" @selected(old('mode', ($preview['updating'] ?? false) ? 'update' : 'create') === 'update')>Sıra No ile mevcut kaydı güncelle</option>
        </select>
        <p class="form-text">Güncelleme dosyasına kaydın yeni değerlerini yazın. İsteğe bağlı bir alan boş bırakılırsa o alan temizlenir.</p>
        <label class="form-label" for="file">CSV veya XLSX dosyası</label>
        <input class="form-control mb-2" id="file" name="file" type="file" accept=".csv,.xlsx" required>
        <button class="btn btn-primary">Önizle</button>
    </form>
    @if ($preview)
        <h2 class="h5">Önizleme</h2>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th scope="col">Kayıt</th>@if ($preview['updating'] ?? false)<th scope="col">Güncellenecek Sıra No</th>@endif @if ($module === 'products') @foreach ($productColumns as $label)<th scope="col">{{ $label }}</th>@endforeach @else @if ($module === 'customers') <th scope="col">Tür</th> @endif<th scope="col">Ad veya unvan</th><th scope="col">Telefon</th><th scope="col">{{ $module === 'suppliers' ? 'Vade (gün)' : 'Grup' }}</th><th scope="col">Not</th>@endif<th scope="col">Durum</th></tr></thead>
                <tbody>
                    @foreach ($preview['rows'] as $entry)
                        <tr>
                            <td>{{ $entry['line'] }}</td>
                            @if ($preview['updating'] ?? false)<td>{{ $entry['target']['id'] ?? '—' }}</td>@endif
                            @if ($module === 'products')
                                @foreach ($productColumns as $field => $label)<td>{{ $entry['display'][$field] ?? '—' }}</td>@endforeach
                            @else
                            @if ($module === 'customers') <td>{{ ($entry['display']['type'] ?? '') ?: '—' }}</td> @endif
                            <td>{{ $entry['name'] ?? '—' }}</td>
                            <td>{{ ($entry['display']['phone'] ?? '') ?: '—' }}</td>
                            <td>{{ ($entry['display']['group_name'] ?? '') ?: '—' }}</td>
                            <td>{{ ($entry['display']['notes'] ?? '') ?: '—' }}</td>
                            @endif
                            <td>{{ $entry['error'] ?: 'Hazır' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if (! collect($preview['rows'])->contains(fn ($row) => $row['error'] !== ''))
            <form action="{{ route($module.'.import.commit', $company) }}" method="post">
                @csrf
                <input type="hidden" name="token" value="{{ $preview['token'] }}">
                <button class="btn btn-success">Aktarımı onayla</button>
            </form>
        @endif
    @endif
@endsection




