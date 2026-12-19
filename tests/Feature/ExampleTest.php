<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     *
     * @return void
     */
    public function test_database_reset_is_not_exposed_as_a_public_web_route()
    {
        $response = $this->get('/migrate-refresh');

        $response->assertNotFound();
    }
}
