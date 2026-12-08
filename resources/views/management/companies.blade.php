@extends('management.layout')
@section('title', 'Firmalar')

@section('content')
    <h1 class="h3 mb-3">Firmalar</h1>
    <div class="list-group mb-3">
        @forelse ($companies as $company)
            <a class="list-group-item list-group-item-action" href="{{ route('management.dashboard', $company->id) }}">{{ $company->name }}</a>
        @empty
            <p class="text-body-secondary">Etkin firma üyeliğiniz bulunmuyor.</p>
        @endforelse
    </div>
    @if ($companies->previousPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $companies->previousPageUrl() }}">Önceki</a>
    @endif
    @if ($companies->nextPageUrl())
        <a class="btn btn-outline-secondary" href="{{ $companies->nextPageUrl() }}">Sonraki</a>
    @endif
@endsection
