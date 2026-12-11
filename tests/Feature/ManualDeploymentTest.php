<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ManualDeploymentTest extends TestCase
{
    public function test_no_http_route_triggers_a_deployment(): void
    {
        $this->post('/api/deploy')->assertNotFound();

        $deployRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'deploy') || str_starts_with($route->uri(), 'api/'));

        $this->assertCount(0, $deployRoutes);
    }

    public function test_deploy_secret_is_no_longer_configured(): void
    {
        $this->assertNull(config('services.github'));
    }
}
