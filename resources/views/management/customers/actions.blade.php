@php
    $phone = trim((string) $customer->phone);
    $digits = preg_replace('/[^0-9]/', '', $phone);
    $whatsapp = match (true) {
        str_starts_with($phone, '+') => $digits,
        str_starts_with($digits, '00') => substr($digits, 2),
        preg_match('/^0?[1-9][0-9]{9}$/D', $digits) === 1 => '90'.substr($digits, -10),
        preg_match('/^90[1-9][0-9]{9}$/D', $digits) === 1 => $digits,
        default => '',
    };
@endphp

<div class="d-flex flex-wrap align-items-center gap-2">
    <span class="text-body-secondary" >Sıra No {{ $customer->id }}</span>
    <a href="{{ route('customers.edit', [$company, $customer->id]) }}">Düzenle<span class="visually-hidden"> {{ $customer->name }}</span></a>
    <a href="{{ route('customers.addresses.index', [$company, $customer->id]) }}">Adresler<span class="visually-hidden"> {{ $customer->name }}</span></a>
    @if ($canViewAccount ?? false)
        <a href="{{ route('customers.account', [$company, $customer->id]) }}">Cari hesap<span class="visually-hidden"> {{ $customer->name }}</span></a>
    @endif
    @if ($canViewOrders ?? false)
        <a href="{{ route('customers.subscriptions.index', [$company, $customer->id]) }}">Abonelikler<span class="visually-hidden"> {{ $customer->name }}</span></a>
        <a href="{{ route('customers.orders.index', [$company, $customer->id]) }}">Siparişler<span class="visually-hidden"> {{ $customer->name }}</span></a>
    @endif
    @if ($canViewDeposits ?? false)
        <a href="{{ route('customers.deposits.index', [$company, $customer->id]) }}">Depozito<span class="visually-hidden"> {{ $customer->name }}</span></a>
    @endif
    @if (preg_match('/^[1-9][0-9]{7,14}$/D', $whatsapp))
        <a href="https://wa.me/{{ $whatsapp }}" target="_blank" rel="noopener noreferrer">WhatsApp<span class="visually-hidden"> {{ $customer->name }}</span></a>
    @endif
    <a class="btn btn-sm btn-outline-secondary" href="{{ route('customers.history', [$company, $customer->id]) }}" aria-label="{{ $customer->name }} işlem geçmişi" title="İşlem geçmişi">&#128339;</a>
</div>


