@extends('management.layout')
@section('title', 'Müşteri işlem geçmişi')

@section('content')
    <a href="{{ route('customers.index', $company) }}">Müşterilere dön</a>
    <h1 class="h3 my-3">{{ $name }} · İşlem geçmişi</h1>
    @php
        $operations = ['created' => 'Eklendi', 'updated' => 'Güncellendi', 'deactivated' => 'Pasife alındı', 'reactivated' => 'Etkinleştirildi'];
        $fields = ['type' => 'Müşteri türü', 'name' => 'Ad veya unvan', 'phone' => 'Telefon', 'group_name' => 'Müşteri grubu', 'notes' => 'Not', 'active' => 'Durum', 'label' => 'Adres adı', 'province' => 'İl', 'district' => 'İlçe', 'neighborhood' => 'Mahalle', 'street' => 'Cadde veya sokak', 'building' => 'Bina no', 'unit' => 'Daire no', 'directions' => 'Adres tarifi', 'delivery_note' => 'Teslimat notu', 'latitude' => 'Enlem', 'longitude' => 'Boylam'];
        $display = static fn ($field, $value) => match (true) {
            $value === null => '—',
            $field === 'active' => $value ? 'Etkin' : 'Pasif',
            $field === 'type' => $value === 'individual' ? 'Bireysel' : 'Kurumsal',
            default => $value,
        };
    @endphp
    <div class="list-group mb-3">
        @forelse ($entries as $entry)
            <article class="list-group-item">
                <h2 class="h6">{{ $entry->address_id ? 'Adres · ' : '' }}{{ $operations[$entry->operation] }}</h2>
                <p>{{ $entry->actor_name }} · {{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i:s') }}</p>
                <dl class="mb-0">
                    @foreach ($entry->changes as $field => $change)
                        <dt>{{ $fields[$field] }}</dt>
                        <dd>{{ $display($field, $change['from']) }} → {{ $display($field, $change['to']) }}</dd>
                    @endforeach
                </dl>
            </article>
        @empty
            <p>Henüz işlem geçmişi yok.</p>
        @endforelse
    </div>
    @if ($entries->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->previousPageUrl() }}">Önceki</a> @endif
    @if ($entries->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $entries->nextPageUrl() }}">Sonraki</a> @endif
@endsection

