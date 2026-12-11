<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
