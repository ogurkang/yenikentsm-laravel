<?php

namespace Tests\Feature;

use Tests\TestCase;

class LandingPageTest extends TestCase
{
    public function test_guests_see_the_public_landing_page(): void
    {
        $this->withoutVite();

        $this->get(route('landing'))
            ->assertOk()
            ->assertSee('Yenikent Su Dağıtım Merkezi')
            ->assertSee('Ürünleri incele')
            ->assertSee(route('login'));
    }
}
