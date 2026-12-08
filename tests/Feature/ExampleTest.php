<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_guests_see_the_public_home_page(): void
    {
        $response = $this->get('/');

        $response->assertOk()->assertSee('Yenikent Su Dağıtım Merkezi');
    }
}
