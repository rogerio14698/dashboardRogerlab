<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NoIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_and_private_pages_tell_crawlers_not_to_index(): void
    {
        $tag = '<meta name="robots" content="noindex, nofollow">';

        $this->get('/login')->assertOk()->assertSee($tag, false);
        $this->actingAs(User::factory()->admin()->create())->get('/dashboard')->assertOk()->assertSee($tag, false);
    }

    public function test_robots_txt_disallows_everything(): void
    {
        $robots = file_get_contents(public_path('robots.txt'));

        $this->assertMatchesRegularExpression('/^User-agent: \*\R+(#.*\R)*Disallow: \/\s*$/m', $robots);
    }
}
