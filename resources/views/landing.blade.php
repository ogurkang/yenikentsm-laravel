@extends('management.layout')

@section('title', 'Ana sayfa')

@section('content')
    <div class="landing-page">
        <section class="landing-hero">
            <div class="landing-hero-copy">
                <span class="landing-eyebrow">Su dağıtımını kolaylaştırıyoruz</span>
                <h1>Yenikent Su Dağıtım Merkezi</h1>
                <p>Ürünlerinizi, müşterilerinizi ve teslimat planlarınızı tek bir yerden yönetin.</p>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-primary btn-lg" href="{{ route('login') }}">Yönetim paneline giriş</a>
                    <a class="btn btn-outline-secondary btn-lg" href="#urunler">Ürünleri incele</a>
                </div>
            </div>
            <div class="landing-hero-mark" aria-hidden="true">
                <span>YENİKENT</span>
                <span>SU</span>
                <span>DAĞITIM</span>
                <span>MERKEZİ</span>
            </div>
        </section>

        <section class="landing-section" id="urunler">
            <div class="landing-section-heading">
                <span class="landing-eyebrow">Ürünler</span>
                <h2>Günlük su ihtiyacınız için</h2>
                <p>İşletmenizin ürün kataloğunu, fiyatlarını ve stok durumunu yönetim panelinden kolayca takip edin.</p>
            </div>
            <div class="row g-3">
                <div class="col-md-4">
                    <article class="landing-product-card">
                        <div class="landing-product-icon">19L</div>
                        <h3>19 Litre Damacana</h3>
                        <p>Ev ve iş yerleri için düzenli damacana su teslimatı.</p>
                    </article>
                </div>
                <div class="col-md-4">
                    <article class="landing-product-card">
                        <div class="landing-product-icon">PET</div>
                        <h3>Pet Şişe Su</h3>
                        <p>Günlük kullanım ve işletmeler için pratik ambalaj seçenekleri.</p>
                    </article>
                </div>
                <div class="col-md-4">
                    <article class="landing-product-card">
                        <div class="landing-product-icon">B</div>
                        <h3>Bardak Su</h3>
                        <p>Toplantı, etkinlik ve işletmeler için kolay servis çözümü.</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="landing-feature-strip">
            <div>
                <strong>Müşteri ve sipariş yönetimi</strong>
                <span>Kayıtları ve teslimat geçmişini düzenli tutun.</span>
            </div>
            <div>
                <strong>Planlı teslimat</strong>
                <span>Günlük seferleri ve sipariş sırasını yönetin.</span>
            </div>
            <div>
                <strong>Stok ve kasa takibi</strong>
                <span>İşletmenizin önemli bilgilerini tek panelde görün.</span>
            </div>
        </section>
    </div>
@endsection
