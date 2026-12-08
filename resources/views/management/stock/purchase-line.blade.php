<fieldset class="row g-2 border rounded mx-0 mb-3 p-2" data-purchase-line>
    <legend class="float-none w-auto px-1 fs-6 mb-0">Ürün kalemi</legend>
    <label class="col-sm-6 col-lg-2 form-label">Ürün Sıra No
        <input class="form-control" type="number" min="1" name="lines[{{ $index }}][product_id]" value="{{ $line['product_id'] ?? '' }}" required>
    </label>
    <label class="col-sm-6 col-lg-2 form-label">Adet
        <input class="form-control" type="number" min="1" max="1000000000" name="lines[{{ $index }}][quantity]" value="{{ $line['quantity'] ?? '' }}" required>
    </label>
    @foreach (['unit_price' => 'Birim fiyat', 'unit_discount' => 'Birim iskonto', 'unit_extra_cost' => 'Birim ek maliyet'] as $field => $label)
        <label class="col-sm-6 col-lg-2 form-label">{{ $label }}
            <input class="form-control" name="lines[{{ $index }}][{{ $field }}]" value="{{ $line[$field] ?? '' }}" inputmode="decimal" maxlength="13" @required($field === 'unit_price')>
        </label>
    @endforeach
    <div class="col-lg-2 align-self-center"><button type="button" class="btn btn-outline-secondary btn-sm" data-remove-line>Kalemi kaldır</button></div>
</fieldset>
