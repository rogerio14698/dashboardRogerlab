<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_is_available_to_guests(): void
    {
        $this->get('/login')->assertOk()->assertSee(route('login.store'), false);
    }

    public function test_valid_credentials_start_a_session_and_redirect_to_the_dashboard(): void
    {
        $user = User::factory()->admin()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertOk();
    }

    public function test_the_session_id_is_regenerated_on_login(): void
    {
        $user = User::factory()->admin()->create();

        $this->get('/login');
        $before = session()->getId();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);

        $this->assertNotSame($before, session()->getId());
    }

    public function test_failed_login_does_not_reveal_whether_the_account_exists(): void
    {
        $user = User::factory()->admin()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'incorrecta'])->assertSessionHasErrors('email');
        $wrongPassword = session('errors')->first('email');

        $this->post('/login', ['email' => 'nadie@example.test', 'password' => 'incorrecta'])->assertSessionHasErrors('email');
        $unknownEmail = session('errors')->first('email');

        $this->assertGuest();
        $this->assertSame($wrongPassword, $unknownEmail);
    }

    public function test_login_is_blocked_after_repeated_failed_attempts_even_with_the_right_password(): void
    {
        $user = User::factory()->admin()->create();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'incorrecta'])->assertStatus(302);
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'incorrecta'])->assertStatus(429);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_throttling_is_per_account_and_ip_not_global(): void
    {
        $user = User::factory()->admin()->create();

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post('/login', ['email' => 'otra@example.test', 'password' => 'incorrecta']);
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
    }

    public function test_logout_invalidates_the_session(): void
    {
        $user = User::factory()->admin()->create();

        $this->actingAs($user)->post('/logout')->assertRedirect('/');

        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_logout_invalidates_the_session_and_regenerates_the_csrf_token(): void
    {
        $user = User::factory()->admin()->create();

        $this->withSession(['_token' => 'token-anterior', 'dato' => 'valor'])->actingAs($user);
        $idBefore = session()->getId();

        $this->post('/logout')->assertRedirect('/');

        $this->assertGuest();
        $this->assertNotSame($idBefore, session()->getId());
        $this->assertNotSame('token-anterior', session()->token());
        $this->assertNull(session('dato'));
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_login_uses_the_fortify_rate_limiter_with_two_limits(): void
    {
        $this->assertSame('login', config('fortify.limiters.login'));

        $route = app('router')->getRoutes()->getByName('login.store');
        $this->assertContains('throttle:login', $route->gatherMiddleware());

        $limiter = RateLimiter::limiter('login');
        $request = Request::create('/login', 'POST', ['email' => 'Admin@Example.test'], server: ['REMOTE_ADDR' => '203.0.113.7']);
        [$perAccount, $perIp] = $limiter($request);

        $this->assertSame(5, $perAccount->maxAttempts);
        $this->assertSame('admin@example.test|203.0.113.7', $perAccount->key);
        $this->assertSame(20, $perIp->maxAttempts);
        $this->assertSame('203.0.113.7', $perIp->key);
    }

    public function test_the_limit_is_per_email_and_ip_so_another_ip_is_not_blocked(): void
    {
        $user = User::factory()->admin()->create();
        $attacker = ['REMOTE_ADDR' => '203.0.113.7'];

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables($attacker)->post('/login', ['email' => $user->email, 'password' => 'mala']);
        }
        $this->withServerVariables($attacker)->post('/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/dashboard');
    }

    public function test_a_general_per_ip_limit_applies_across_different_emails(): void
    {
        $ip = ['REMOTE_ADDR' => '203.0.113.50'];

        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables($ip)->post('/login', ['email' => "usuario{$i}@example.test", 'password' => 'mala'])->assertStatus(302);
        }

        $this->withServerVariables($ip)->post('/login', ['email' => 'usuario21@example.test', 'password' => 'mala'])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_failed_attempts_never_authenticate(): void
    {
        $user = User::factory()->admin()->create();

        foreach (['', 'mala', 'PASSWORD', 'password '] as $password) {
            $this->post('/login', ['email' => $user->email, 'password' => $password]);
            $this->assertGuest();
        }
    }

    public function test_authenticated_users_are_redirected_away_from_the_login_page(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/login')->assertRedirect();
    }

    public function test_features_without_an_interface_are_not_exposed(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->postJson('/user/two-factor-authentication')->assertNotFound();
        $this->getJson('/user/two-factor-qr-code')->assertNotFound();
        $this->getJson('/passkeys/login/options')->assertNotFound();
        $this->putJson('/user/password')->assertNotFound();
        $this->putJson('/user/profile-information')->assertNotFound();
        $this->getJson('/register')->assertNotFound();
    }
}
