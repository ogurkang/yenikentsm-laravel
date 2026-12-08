<strong>{{ $address->label }}</strong> · {{ $address->district }} / {{ $address->province }}
<div>{{ $address->neighborhood }} {{ $address->street }}
    @if ($address->building !== null) No: {{ $address->building }} @endif
    @if ($address->unit !== null) Daire: {{ $address->unit }} @endif
</div>
@if ($address->directions !== null)<div>Tarif: {{ $address->directions }}</div>@endif
@if ($address->delivery_note !== null)<div>Teslimat notu: {{ $address->delivery_note }}</div>@endif
@if ($address->latitude !== null && $address->longitude !== null)<div>Konum: {{ $address->latitude }}, {{ $address->longitude }}</div>@endif
