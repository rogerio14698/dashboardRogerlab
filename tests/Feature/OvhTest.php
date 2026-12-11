<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Integración con OVHcloud: siempre con Http::fake, nunca contra la API real ni con reinicios reales. */
class OvhTest extends TestCase
{
    use RefreshDatabase;

    private const AS = 'secreto-app-123';

    private const CK = 'consumer-456';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.ovh' => [
            'endpoint' => 'https://eu.api.ovh.com/1.0',
            'application_key' => 'app-key',
            'application_secret' => self::AS,
            'consumer_key' => self::CK,
        ]]);
    }

    private function fakeOvh(array $overrides = []): void
    {
        Http::fake($overrides + [
            '*/auth/time' => Http::response('1700000000'),
            '*/vps/vps-1.vps.ovh.net/serviceInfos' => Http::response(['status' => 'ok', 'creation' => '2025-01-01', 'expiration' => '2027-01-01']),
            '*/vps/vps-1.vps.ovh.net/reboot' => Http::response(['id' => 99, 'state' => 'todo', 'type' => 'rebootVm']),
            '*/vps/vps-1.vps.ovh.net' => Http::response(['displayName' => 'Principal', 'state' => 'running', 'model' => ['name' => 'vps-2025', 'disk' => 80], 'vcore' => 4, 'memoryLimit' => 8192, 'zone' => 'Region OpenStack']),
            '*/vps' => Http::response(['vps-1.vps.ovh.net']),
            '*/services/7' => Http::response(['resource' => ['displayName' => 'Mi VPS', 'state' => 'active', 'product' => ['name' => 'vps']], 'billing' => ['expirationDate' => '2027-01-01']]),
            '*/services' => Http::response([7]),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    public function test_requests_are_signed_as_documented_and_use_the_official_endpoint(): void
    {
        $this->fakeOvh();
        $this->actingAs($this->admin())->get('/ovh')->assertOk();

        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/vps')) {
                return false;
            }
            $expected = '$1$'.sha1(self::AS.'+'.self::CK.'+GET+'.$request->url().'++'.$request->header('X-Ovh-Timestamp')[0]);

            return $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://eu.api.ovh.com/1.0/')
                && $request->header('X-Ovh-Signature')[0] === $expected
                && $request->header('X-Ovh-Application')[0] === 'app-key'
                && $request->header('X-Ovh-Consumer')[0] === self::CK;
        });
    }

    public function test_the_page_shows_vps_and_services_without_exposing_credentials(): void
    {
        $this->fakeOvh();

        $this->actingAs($this->admin())->get('/ovh')->assertOk()
            ->assertSee('Principal')->assertSee('running')->assertSee('vps-2025')->assertSee('8192 MB')->assertSee('Mi VPS')
            ->assertDontSee(self::AS)->assertDontSee(self::CK);
    }

    public function test_only_read_requests_are_made_when_viewing(): void
    {
        $this->fakeOvh();
        $this->actingAs($this->admin())->get('/ovh');

        Http::assertSent(fn (Request $r) => true);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function test_without_credentials_the_page_explains_it_and_calls_nothing(): void
    {
        Http::fake();
        config(['services.ovh.application_secret' => null]);

        $this->actingAs($this->admin())->get('/ovh')->assertOk()->assertSee('no está configurada');

        Http::assertNothingSent();
    }

    public function test_provider_errors_are_shown_without_internal_details(): void
    {
        $this->fakeOvh(['*/vps' => Http::response(['class' => 'Client::Forbidden', 'message' => 'detalle-interno'], 403)]);

        $this->actingAs($this->admin())->get('/ovh')->assertOk()
            ->assertSee('HTTP 403')->assertSee('permisos insuficientes')->assertDontSee('detalle-interno');
    }

    public function test_an_unreachable_provider_does_not_break_the_page(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));

        $this->actingAs($this->admin())->get('/ovh')->assertOk()->assertSee('No se ha podido conectar con OVHcloud.');
    }

    public function test_a_non_official_endpoint_is_refused_and_no_keys_are_sent(): void
    {
        Http::fake();
        config(['services.ovh.endpoint' => 'https://evil.example.test/1.0']);

        $this->actingAs($this->admin())->get('/ovh')->assertOk()->assertSee('no es uno de los oficiales');

        Http::assertNothingSent();
    }

    public function test_reboot_requires_the_typed_vps_name_and_is_audited(): void
    {
        $this->fakeOvh();
        $this->actingAs($this->admin());

        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', [])->assertRedirect(route('ovh.index'))->assertSessionHas('error');
        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', ['confirm_name' => 'otro'])->assertRedirect(route('ovh.index'))->assertSessionHas('error');
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        $this->assertSame(0, ActivityLog::count());

        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', ['confirm_name' => 'vps-1.vps.ovh.net'])
            ->assertRedirect(route('ovh.index'))->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/vps/vps-1.vps.ovh.net/reboot'));
        $this->assertSame(['attempt', 'success'], ActivityLog::orderBy('id')->pluck('result')->all());
        $log = ActivityLog::where('result', 'success')->first();
        $this->assertSame('ovh.vps.reboot', $log->action);
        $this->assertSame(ActivityLog::where('result', 'attempt')->value('id'), $log->context['attempt_id']);
        $this->assertStringNotContainsString(self::AS, json_encode($log));
    }

    public function test_a_vps_that_is_not_in_the_account_cannot_be_rebooted(): void
    {
        $this->fakeOvh();

        $this->actingAs($this->admin())->post('/ovh/vps/vps-999.vps.ovh.net/reboot', ['confirm_name' => 'vps-999.vps.ovh.net'])
            ->assertRedirect(route('ovh.index'))->assertSessionHas('error');

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        $this->assertSame('failed', ActivityLog::orderByDesc('id')->first()->result);
    }

    public function test_malformed_service_names_are_rejected_before_any_request(): void
    {
        $this->fakeOvh();

        $this->actingAs($this->admin())->post('/ovh/vps/..%2Fx/reboot', ['confirm_name' => '..%2Fx'])->assertNotFound();
        $this->actingAs($this->admin())->post('/ovh/vps/-bad/reboot', ['confirm_name' => '-bad'])->assertRedirect(route('ovh.index'))->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_a_failed_reboot_is_reported_and_audited_as_failed(): void
    {
        $this->fakeOvh(['*/reboot' => Http::response(['message' => 'x'], 500)]);

        $this->actingAs($this->admin())->post('/ovh/vps/vps-1.vps.ovh.net/reboot', ['confirm_name' => 'vps-1.vps.ovh.net'])
            ->assertRedirect(route('ovh.index'))->assertSessionHas('error');

        $this->assertSame('failed', ActivityLog::orderByDesc('id')->first()->result);
    }

    public function test_authorization_is_enforced_per_operation(): void
    {
        $this->fakeOvh();
        config(['permissions.roles.reader' => ['ovh.view']]);
        $reader = User::factory()->create(['role' => 'reader']);

        $this->get('/ovh')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get('/ovh')->assertForbidden();
        $this->actingAs($reader)->get('/ovh')->assertOk()->assertDontSee('Reiniciar VPS');
        $this->actingAs($reader)->post('/ovh/vps/vps-1.vps.ovh.net/reboot', ['confirm_name' => 'vps-1.vps.ovh.net'])->assertForbidden();

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_reboot_is_rate_limited(): void
    {
        $this->fakeOvh();
        $this->actingAs($this->admin());

        for ($i = 0; $i < 3; $i++) {
            $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', ['confirm_name' => 'x']);
        }

        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', ['confirm_name' => 'vps-1.vps.ovh.net'])->assertStatus(429);
    }

    public function test_a_second_reboot_of_the_same_vps_is_refused_while_the_lock_is_held(): void
    {
        $this->fakeOvh();
        $this->actingAs($this->admin());
        $payload = ['confirm_name' => 'vps-1.vps.ovh.net'];

        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', $payload)->assertSessionHas('success');
        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', $payload)->assertSessionHas('error');

        $posts = 0;
        Http::assertSent(function (Request $r) use (&$posts) {
            $posts += $r->method() === 'POST' ? 1 : 0;

            return true;
        });
        $this->assertSame(1, $posts, 'Solo una petición de reinicio debe llegar a OVHcloud.');
    }

    public function test_the_lock_is_released_when_ovh_rejects_the_reboot_so_it_can_be_retried(): void
    {
        $this->fakeOvh(['*/reboot' => Http::sequence()->push(['message' => 'x'], 500)->push(['id' => 1, 'state' => 'todo', 'type' => 'rebootVm'])]);
        $this->actingAs($this->admin());
        $payload = ['confirm_name' => 'vps-1.vps.ovh.net'];

        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', $payload)->assertSessionHas('error');
        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', $payload)->assertSessionHas('success');
    }

    public function test_a_failed_auth_time_lookup_is_not_cached(): void
    {
        $this->fakeOvh(['*/auth/time' => Http::sequence()->push('error', 500)->push('not-a-number')->push('', 200)->whenEmpty(Http::response('not-a-number'))]);
        $this->actingAs($this->admin());

        $this->get('/ovh')->assertOk();
        $this->assertNull(Cache::get('ovh.time_delta'));
    }

    public function test_a_valid_auth_time_is_cached(): void
    {
        $this->fakeOvh();
        $this->actingAs($this->admin())->get('/ovh')->assertOk();

        $this->assertIsInt(Cache::get('ovh.time_delta'));
    }

    public function test_if_the_audit_cannot_be_written_the_reboot_is_not_requested(): void
    {
        $this->fakeOvh();
        $this->actingAs($this->admin());
        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->post('/ovh/vps/vps-1.vps.ovh.net/reboot', ['confirm_name' => 'vps-1.vps.ovh.net'])->assertSessionHas('error');

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }}
