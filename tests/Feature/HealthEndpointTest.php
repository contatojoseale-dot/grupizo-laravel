<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class HealthEndpointTest extends TestCase
{
    public function testHealthEndpointReturnsOk(): void
    {
        $response = $this->get('/up');

        $response->assertOk();
    }
}
