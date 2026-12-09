<!doctype html>
<html lang="tr" data-bs-theme="light" data-lte-color-mode="off">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') | {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
@php
    $companyId = request()->route('company');
    $modules = [];
    $showDashboard = false;

    if (auth()->check() && $companyId !== null) {
        $authorization = app(\App\Authorization\CompanyAuthorization::class);
        $user = auth()->user();
        $showDashboard = $authorization->allows($user, (int) $companyId, 'management.view');
        $modules = collect([
            ['customers', 'Müşteriler', 'Müşteri kartları ve siparişler'],
            ['suppliers', 'Tedarikçiler', 'Tedarikçi kartları ve cari hesaplar'],
            ['products', 'Ürünler', 'Ürün kartları ve fiyatlar'],
            ['stock', 'Depolar ve stok', 'Depolar ve stok hareketleri'],
            ['vehicles', 'Araçlar ve dağıtım', 'Araç bilgileri ve kapasite hazırlığı'],
            ['delivery_runs', 'Dağıtım planı', 'Günlük seferler ve dağıtıcı atamaları'],
            ['empty_packages', 'Boş ambalaj stoku', 'Depo ve araçlardaki boş ambalajlar'],
            ['treasury', 'Kasa ve banka', 'Hesaplar ve para hareketleri'],
            ['expenses', 'Giderler', 'Gider kayıtları ve ödemeler'],
            ['reports', 'Raporlar', 'Filtreli satış, tahsilat ve kârlılık raporları'],
        ])->filter(fn ($module) => $authorization->allows($user, (int) $companyId, $module[0].'.view'));
    }
@endphp
<body @auth class="layout-fixed sidebar-expand-lg" @else class="market-guest" @endauth>
    <div class="app-wrapper">
        <header class="app-header navbar">
            <div class="container-fluid gap-2 px-3 px-lg-4">
                @auth
                    <button type="button" class="btn btn-outline-secondary market-menu-toggle" data-lte-toggle="sidebar" aria-label="Menüyü aç veya kapat" aria-controls="market-sidebar">
                        <span aria-hidden="true">☰</span>
                    </button>
                    <span class="market-page-title text-truncate">@yield('title')</span>
                @else
                    <a class="market-brand" href="{{ url('/') }}" aria-label="{{ config('app.name') }}">
                        <img class="market-logo" src="{{ asset('images/ysdm.jpg') }}" alt="{{ config('app.name') }}">
                    </a>
                @endauth
                <div class="ms-auto d-flex align-items-center gap-2">
                    <select id="market-theme" class="form-select form-select-sm w-auto" aria-label="Renk teması">
                        <option value="system">Sistem</option>
                        <option value="light">Açık</option>
                        <option value="dark">Koyu</option>
                    </select>
                    @auth
                        @if (auth()->user()->isPlatformAdmin())
                            <a class="btn btn-sm btn-outline-secondary text-nowrap" href="{{ route('platform.account') }}">Hesabım</a>
                        @endif
                        <form action="{{ route('logout') }}" method="post">
                            @csrf
                            <button class="btn btn-sm btn-outline-secondary text-nowrap">Çıkış yap</button>
                        </form>
                    @else
                        <a class="btn btn-sm btn-primary text-nowrap" href="{{ route('login') }}">Giriş yap</a>
                    @endauth
                </div>
            </div>
        </header>
        @auth
            <aside class="app-sidebar market-sidebar" id="market-sidebar" data-bs-theme="dark">
                <div class="sidebar-brand">
                    <a class="market-brand" href="{{ route('companies.index') }}" aria-label="{{ config('app.name') }}">
                        <img class="market-logo" src="{{ asset('images/ysdm.jpg') }}" alt="{{ config('app.name') }}">
                    </a>
                </div>
                <div class="sidebar-wrapper">
                    <nav aria-label="Yönetim menüsü">
                        <ul class="nav sidebar-menu flex-column">
                            <li class="nav-item">
                                <a class="nav-link @if(request()->routeIs('companies.index')) active @endif" href="{{ route('companies.index') }}" @if(request()->routeIs('companies.index')) aria-current="page" @endif>
                                    <span class="market-nav-marker" aria-hidden="true"></span><p>Firmalar</p>
                                </a>
                            </li>
                            @if ($showDashboard)
                                <li class="nav-item">
                                    <a class="nav-link @if(request()->routeIs('management.*')) active @endif" href="{{ route('management.dashboard', $companyId) }}" @if(request()->routeIs('management.dashboard')) aria-current="page" @endif>
                                        <span class="market-nav-marker" aria-hidden="true"></span><p>Yönetim</p>
                                    </a>
                                </li>
                            @endif
                            @foreach ($modules as [$module, $label])
                                <li class="nav-item">
                                    <a class="nav-link @if(request()->routeIs($module.'.*')) active @endif" href="{{ route($module.'.index', $companyId) }}" @if(request()->routeIs($module.'.index')) aria-current="page" @endif>
                                        <span class="market-nav-marker" aria-hidden="true"></span><p>{{ $label }}</p>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </nav>
                </div>
            </aside>
        @endauth
        <main class="app-main">
            <div class="container-fluid market-content px-3 px-lg-4 py-4">
                @yield('content')
                @if (request()->routeIs('management.dashboard'))
                    @include('management.dashboard-modules')
                @endif
            </div>
        </main>
    </div>
</body>
</html>
