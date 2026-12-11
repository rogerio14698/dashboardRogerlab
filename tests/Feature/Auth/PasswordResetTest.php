<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'una-contrasena-nueva-123';

    private function requestResetToken(User $user): string
    {
        Notification::fake();

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        return $token;
    }

    private function resetPassword(User $user, string $token, string $password = self::NEW_PASSWORD)
    {
        return $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }

    public function test_request_and_reset_pages_render(): void
    {
        $this->get('/forgot-password')->assertOk()->assertSee(route('password.email'), false);
        $this->get('/reset-password/abc?email=a@example.test')->assertOk()->assertSee('name="token" value="abc"', false);
    }

    public function test_requesting_a_link_sends_the_reset_notification_with_a_link_to_this_application(): void
    {
        Notification::fake();
        $user = User::factory()->admin()->create();

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $mail = $notification->toMail($user);

            return str_starts_with($mail->actionUrl, url('/reset-password/'.$notification->token));
        });
    }

    public function test_the_link_lifetime_is_limited(): void
    {
        $this->assertLessThanOrEqual(60, config('auth.passwords.users.expire'));
    }

    public function test_unknown_and_known_emails_get_the_same_response_and_no_mail_for_unknown(): void
    {
        Notification::fake();
        $user = User::factory()->admin()->create();

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
        $known = session('status');
        $this->post('/forgot-password', ['email' => 'nadie@example.test'])->assertSessionHasNoErrors();
        $unknown = session('status');

        $this->assertNotNull($known);
        $this->assertSame($known, $unknown);
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        Notification::assertCount(1);
    }

    public function test_repeated_requests_do_not_send_more_mail_within_the_throttle_window(): void
    {
        Notification::fake();
        $user = User::factory()->admin()->create();

        $this->post('/forgot-password', ['email' => $user->email]);
        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_a_valid_token_resets_the_password_and_the_new_password_allows_login(): void
    {
        $user = User::factory()->admin()->create();
        $token = $this->requestResetToken($user);

        $this->resetPassword($user, $token)->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => $user->email, 'password' => self::NEW_PASSWORD])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_token_can_only_be_used_once(): void
    {
        $user = User::factory()->admin()->create();
        $token = $this->requestResetToken($user);

        $this->resetPassword($user, $token)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        $this->resetPassword($user, $token, 'otra-contrasena-distinta-456')->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_an_invalid_token_does_not_change_the_password(): void
    {
        $user = User::factory()->admin()->create();
        $this->requestResetToken($user);

        $this->resetPassword($user, 'token-inventado')->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_an_expired_token_does_not_change_the_password(): void
    {
        $user = User::factory()->admin()->create();
        $token = $this->requestResetToken($user);

        $this->travel(config('auth.passwords.users.expire') + 1)->minutes();

        $this->resetPassword($user, $token)->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_the_generic_responses_resolve_from_the_container_as_fortify_requests_them(): void
    {
        foreach ([
            \Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse::class,
            \Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse::class,
        ] as $contract) {
            $this->assertInstanceOf(\App\Http\Responses\GenericPasswordResetLinkResponse::class, app($contract, ['status' => 'passwords.sent']));
            $this->assertInstanceOf(\App\Http\Responses\GenericPasswordResetLinkResponse::class, app($contract));
        }
    }

    public function test_known_and_unknown_emails_get_an_identical_public_response(): void
    {
        Notification::fake();
        $user = User::factory()->admin()->create();

        $known = $this->from('/forgot-password')->post('/forgot-password', ['email' => $user->email]);
        $unknown = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nadie@example.test']);

        foreach ([$known, $unknown] as $response) {
            $response->assertRedirect('/forgot-password')->assertSessionHasNoErrors();
        }
        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame($known->headers->get('Location'), $unknown->headers->get('Location'));
        $this->assertSame(
            'Si el correo corresponde a una cuenta, recibirás un enlace para restablecer la contraseña.',
            session('status'),
        );
    }

    public function test_the_response_to_a_throttled_request_does_not_reveal_the_account_either(): void
    {
        Notification::fake();
        $user = User::factory()->admin()->create();

        $this->post('/forgot-password', ['email' => $user->email]);
        $throttled = $this->from('/forgot-password')->post('/forgot-password', ['email' => $user->email]);

        $throttled->assertSessionHasNoErrors()->assertSessionHas('status');
    }

    public function test_the_reset_mail_does_not_contain_the_password_or_its_hash(): void
    {
        Notification::fake();
        $plain = 'clave-actual-exclusiva-del-test-9X7';
        $user = User::factory()->admin()->create(['password' => $plain]);
        $hash = $user->fresh()->password;
        $this->assertNotSame($plain, $hash);

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user, $plain, $hash) {
            $mail = $notification->toMail($user);
            $body = implode("\n", [...$mail->introLines, ...$mail->outroLines, $mail->actionUrl, $mail->actionText]);

            return str_contains($body, '/reset-password/'.$notification->token)
                && ! str_contains($body, $plain)
                && ! str_contains($body, $hash);
        });
    }

    public function test_the_stored_token_is_hashed_and_the_plain_token_is_only_in_the_mail(): void
    {
        $user = User::factory()->admin()->create();
        $token = $this->requestResetToken($user);

        $stored = DB::table('password_reset_tokens')->where('email', $user->email)->value('token');

        $this->assertNotSame($token, $stored);
        $this->assertTrue(Hash::check($token, $stored));
    }

    public function test_a_token_for_one_account_cannot_reset_another(): void
    {
        $user = User::factory()->admin()->create();
        $other = User::factory()->create();
        $token = $this->requestResetToken($user);

        $this->resetPassword($other, $token)->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('password', $other->fresh()->password));
    }

    public function test_the_password_confirmation_must_match(): void
    {
        $user = User::factory()->admin()->create();
        $token = $this->requestResetToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => 'otra-distinta-123456',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_a_password_of_exactly_twelve_characters_is_accepted_and_eleven_is_not(): void
    {
        $user = User::factory()->admin()->create();
        $token = $this->requestResetToken($user);

        $this->resetPassword($user, $token, str_repeat('a', 11))->assertSessionHasErrors('password');
        $this->resetPassword($user, $token, str_repeat('a', 12))->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(str_repeat('a', 12), $user->fresh()->password));
    }

    public function test_a_weak_password_is_rejected(): void
    {
        $user = User::factory()->admin()->create();
        $token = $this->requestResetToken($user);

        $this->resetPassword($user, $token, 'corta')->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_resetting_closes_other_open_sessions_stored_in_the_database(): void
    {
        $user = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        foreach ([[$user->id, 's1'], [$other->id, 's2']] as [$userId, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => time()]);
        }

        config(['session.driver' => 'database']);
        app(ResetUserPassword::class)->reset($user, [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        $this->assertDatabaseMissing('sessions', ['id' => 's1']);
        $this->assertDatabaseHas('sessions', ['id' => 's2']);
    }
}
