@extends('management.layout')
@section('title', 'Abonelikler')
@section('content')
    <div class="d-flex justify-content-between align-items-center mb-3"><div><a href="{{ route('customers.orders.index', [$company, $customer]) }}">Siparişlere dön</a><h1 class="h3 mt-2">Abonelikler</h1></div><a class="btn btn-primary" href="{{ route('customers.subscriptions.create', [$company, $customer]) }}">Abonelik ekle</a></div>
    @if (session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Ad</th><th>Sıklık</th><th>Sonraki sipariş</th><th>Durum</th><th></th></tr></thead><tbody>
    @forelse ($subscriptions as $subscription)<tr><td>{{ $subscription->name }}</td><td>{{ ['daily' => 'Günlük', 'weekly' => 'Haftalık', 'biweekly' => 'İki haftada bir', 'monthly' => 'Aylık', 'weekdays' => 'Seçili günler', 'custom' => 'Özel aralık'][$subscription->frequency] ?? $subscription->frequency }}</td><td>{{ $subscription->next_order_date }}</td><td>{{ ['active' => 'Aktif', 'paused' => 'Duraklatıldı', 'completed' => 'Tamamlandı', 'cancelled' => 'Sonlandırıldı'][$subscription->status] ?? $subscription->status }}</td><td>@if ($subscription->status === 'active')<a href="{{ route('customers.subscriptions.edit', [$company, $customer, $subscription->id]) }}">Düzenle</a><form class="d-inline" method="post" action="{{ route('customers.subscriptions.cancel', [$company, $customer, $subscription->id]) }}">@csrf<button class="btn btn-link btn-sm text-danger">Sonlandır</button></form>@endif</td></tr>@empty<tr><td colspan="5">Henüz abonelik yok.</td></tr>@endforelse
    </tbody></table></div>{{ $subscriptions->links() }}
@endsection
