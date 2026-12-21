<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_home_page_leads_to_the_panel(): void
    {
        $this->get('/')->assertRedirect('/admin');
        $this->get('/up')->assertOk();
    }
}
