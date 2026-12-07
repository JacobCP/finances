<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_home_route_leads_to_the_dashboard(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
    }
}
