@extends('management.layout')
@section('title', 'Mal alımları')

@section('content')
    <a href="{{ route('stock.show', [$company, $warehouse]) }}">Stok hareketlerine dön</a>
    <h1 class="h3 my-3">{{ $name }} · Mal alımları</h1>
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif
    @if ($canCreate)
        <form method="post" class="mb-4" action="{{ route('stock.purchases.store', [$company, $warehouse]) }}">
            @csrf
            <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
            <div class="row g-3 mb-3">
                <label class="col-sm-6 col-lg-3 form-label">Tedarikçi Sıra No
                    <input class="form-control" type="number" min="1" name="supplier_id" value="{{ old('supplier_id') }}" required>
                </label>
                <label class="col-sm-6 col-lg-3 form-label">Belge numarası
                    <input class="form-control" name="document_number" maxlength="100" value="{{ old('document_number') }}" required>
                </label>
                <label class="col-sm-6 col-lg-3 form-label">Belge tarihi
                    <input class="form-control" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" name="document_date" value="{{ old('document_date') }}" required>
                </label>
                <label class="col-sm-6 col-lg-3 form-label">Vade tarihi (isteğe bağlı)
                    <input class="form-control" type="text" placeholder="GG.AA.YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" maxlength="10" pattern="[0-9]{2}([.][0-9]{2}[.]|\x2f[0-9]{2}\x2f)[0-9]{4}" name="due_date" value="{{ old('due_date') }}">
                </label>
            </div>
            <p class="text-body-secondary">Tutarları KDV hariç TL olarak girin. Ek maliyet kullanıyorsanız ürün başına düşen tutarı yazın.</p>
            <div id="purchase-lines">
                @foreach (old('lines') ?: [[]] as $index => $line)
                    @include('management.stock.purchase-line', ['index' => $index, 'line' => $line])
                @endforeach
            </div>
            <template id="purchase-line-template">@include('management.stock.purchase-line', ['index' => 0, 'line' => []])</template>
            <button class="btn btn-outline-secondary" type="button" id="purchase-add-line">Kalem ekle</button>
            <button class="btn btn-primary" type="submit">Mal alımını kaydet</button>
        </form>
        <script>
            (() => {
                const lines = document.getElementById('purchase-lines');
                const add = document.getElementById('purchase-add-line');
                const template = document.getElementById('purchase-line-template');
                function updateFields() {
                    const rows = [...lines.querySelectorAll('[data-purchase-line]')];
                    add.disabled = rows.length >= 10;
                    rows.forEach((row, index) => {
                        row.querySelector('[data-remove-line]').disabled = rows.length === 1;
                        row.querySelectorAll('input[name]').forEach(input => {
                            input.name = input.name.replace(/^lines\[[^\]]+\]/, 'lines[' + index + ']');
                        });
                    });
                }
                add.addEventListener('click', () => {
                    lines.append(template.content.cloneNode(true));
                    updateFields();
                    lines.lastElementChild.querySelector('input').focus();
                });
                lines.addEventListener('click', event => {
                    const remove = event.target.closest('[data-remove-line]');
                    if (remove) {
                        remove.closest('[data-purchase-line]').remove();
                        updateFields();
                        add.focus();
                    }
                });
                updateFields();
            })();
        </script>
    @endif
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Belge</th><th scope="col">Tedarikçi</th><th scope="col">Belge tarihi</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($purchases as $purchase)
                    <tr>
                        <td>{{ $purchase->id }}</td>
                        <td><a href="{{ route('stock.purchases.show', [$company, $warehouse, $purchase->id]) }}">{{ $purchase->document_number }}</a></td>
                        <td>{{ $purchase->supplier_name }}</td><td>{{ \Illuminate\Support\Carbon::parse($purchase->document_date)->format('d.m.Y') }}</td>
                        <td><a href="{{ route('stock.purchases.show', [$company, $warehouse, $purchase->id]) }}#islem-gecmisi" aria-label="Mal alımı işlem geçmişi">&#128339;</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5">Mal alımı kaydı yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($purchases->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $purchases->previousPageUrl() }}">Önceki</a> @endif
    @if ($purchases->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $purchases->nextPageUrl() }}">Sonraki</a> @endif
@endsection
