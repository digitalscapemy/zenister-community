<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_a_successful_response()
    {
        // The health check answers in every edition (the site itself is tested in cloud/tests).
        $this->get('/up')->assertOk();
    }
}
