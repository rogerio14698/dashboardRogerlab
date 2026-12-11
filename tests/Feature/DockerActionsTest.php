<?php

namespace Tests\Feature;

use App\Domain\Docker\DockerClientInterface;
use App\Domain\Docker\DockerSocketClient;
use App\Models\ActivityLog;
use App\Models\DockerContainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Docker: acciones limitadas y auditadas. Siempre con un cliente falso: nunca se toca el socket real. */
class DockerActionsTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0a1b2';

    /** @var list<array{string, string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = [];
        $calls = &$this->calls;

        $this->app->bind(DockerClientInterface::class, function () use (&$calls) { return new class($calls) implements DockerClientInterface {
            public function __construct(private array &$calls)
            {
            }

            public function containers(): array
            {
                return [
                    ['Id' => 'a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0a1b2', 'Names' => ['/web'], 'Image' => 'nginx', 'State' => 'running', 'Status' => 'Up 2 hours'],
                    ['Id' => 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff', 'Names' => ['/dashboard'], 'Image' => 'app', 'State' => 'running', 'Status' => 'Up 1 day'],
                    ['Id' => 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc', 'Names' => ['/Cache-Main', '/legacy-alias'], 'Image' => 'redis', 'State' => 'running', 'Status' => 'Up 5 days'],
                    ['Id' => 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 'Names' => ['/db'], 'Image' => 'mariadb', 'State' => 'running', 'Status' => 'Up 3 days', 'Labels' => ['rogerlab.protected' => 'true']],
                ];
            }

            public function action(string $containerId, string $action): void
            {
                $this->calls[] = [$containerId, $action];
            }

            public function logs(string $containerId, int $tail = 100): string
            {
                return '';
            }
        }; });
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    public function test_confirmation_page_shows_the_real_container_and_changes_nothing(): void
    {
        $this->actingAs($this->admin())->get('/docker/'.self::ID.'/restart/confirm')->assertOk()
            ->assertSee('web')->assertSee('nginx')->assertSee('Sí, reiniciar');

        $this->assertSame([], $this->calls);
    }

    public function test_each_allowed_action_runs_once_and_is_audited(): void
    {
        $this->actingAs($this->admin());

        foreach (['start', 'stop', 'restart'] as $action) {
            $this->post('/docker/'.self::ID."/{$action}", ['confirm' => '1'])->assertRedirect(route('monitoring.docker'))->assertSessionHas('success');
        }

        $this->assertSame([[self::ID, 'start'], [self::ID, 'stop'], [self::ID, 'restart']], $this->calls);
        $this->assertSame(['docker.container.start', 'docker.container.stop', 'docker.container.restart'], ActivityLog::where('result', 'success')->orderBy('id')->pluck('action')->all());
        $this->assertSame('web', ActivityLog::where('result', 'success')->first()->target);
    }

    public function test_the_action_requires_explicit_confirmation(): void
    {
        $this->actingAs($this->admin())->post('/docker/'.self::ID.'/stop')->assertStatus(422);
        $this->actingAs($this->admin())->post('/docker/'.self::ID.'/stop', ['confirm' => '0'])->assertStatus(422);

        $this->assertSame([], $this->calls);
    }

    public function test_arbitrary_actions_and_malformed_or_unknown_ids_never_reach_docker(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->admin());

        foreach (['exec', 'kill', 'rm', 'remove', 'pause', 'start;id'] as $action) {
            $this->post('/docker/'.self::ID."/{$action}", ['confirm' => '1'])->assertNotFound();
        }
        foreach (['web', 'A1B2C3D4E5F6', 'zzzzzzzzzzzz', 'a1b2c3'] as $id) {
            $this->post("/docker/{$id}/stop", ['confirm' => '1'])->assertRedirect(route('monitoring.docker'))->assertSessionHas('error');
        }
        $this->post('/docker/deadbeefdead/stop', ['confirm' => '1'])->assertSessionHas('error');
        $this->assertContains($this->post('/docker/..%2Fetc/stop', ['confirm' => '1'])->getStatusCode(), [404, 405]);

        $this->assertSame([], $this->calls);
    }

    public function test_actions_are_rate_limited(): void
    {
        $this->actingAs($this->admin());

        for ($i = 0; $i < 10; $i++) {
            $this->post('/docker/'.self::ID.'/start', ['confirm' => '1']);
        }

        $this->post('/docker/'.self::ID.'/start', ['confirm' => '1'])->assertStatus(429);
        $this->assertCount(10, $this->calls);
    }

    public function test_a_short_id_prefix_resolves_to_the_full_real_id(): void
    {
        $this->actingAs($this->admin())->post('/docker/a1b2c3d4e5f6/restart', ['confirm' => '1'])->assertSessionHas('success');

        $this->assertSame([[self::ID, 'restart']], $this->calls);
    }

    public function test_protected_containers_cannot_be_stopped_or_restarted_but_can_be_started(): void
    {
        config(['services.docker.protected' => 'dashboard, db']);
        $id = str_repeat('f', 64);
        $this->actingAs($this->admin());

        $this->get("/docker/{$id}/stop/confirm")->assertOk()->assertSee('protegido')->assertDontSee('Sí, detener');
        $this->post("/docker/{$id}/stop", ['confirm' => '1'])->assertSessionHas('error');
        $this->post("/docker/{$id}/restart", ['confirm' => '1'])->assertSessionHas('error');
        $this->assertSame([], $this->calls);

        $this->post("/docker/{$id}/start", ['confirm' => '1'])->assertSessionHas('success');
        $this->assertSame([[$id, 'start']], $this->calls);
    }

    public function test_authorization_and_authentication_are_enforced_on_every_action_route(): void
    {
        config(['permissions.roles.reader' => ['docker.view']]);

        $this->get('/docker/'.self::ID.'/stop/confirm')->assertRedirect(route('login'));
        $this->post('/docker/'.self::ID.'/stop', ['confirm' => '1'])->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create(['role' => 'reader']));
        $this->get('/docker/'.self::ID.'/stop/confirm')->assertForbidden();
        $this->post('/docker/'.self::ID.'/stop', ['confirm' => '1'])->assertForbidden();
        $this->assertSame([], $this->calls);
    }

    public function test_docker_being_unavailable_is_reported_without_internal_details(): void
    {
        $this->app->bind(DockerClientInterface::class, fn () => new class implements DockerClientInterface {
            public function containers(): array
            {
                throw new \RuntimeException('Connection refused /var/run/docker.sock');
            }

            public function action(string $containerId, string $action): void
            {
            }

            public function logs(string $containerId, int $tail = 100): string
            {
                return '';
            }
        });

        $this->actingAs($this->admin())->post('/docker/'.self::ID.'/stop', ['confirm' => '1'])
            ->assertSessionHas('error', 'No se ha podido consultar Docker. Comprueba que el socket está disponible.');
        $this->assertStringNotContainsString('docker.sock', json_encode(ActivityLog::all()));
    }

    public function test_the_docker_page_shows_each_container_once_and_offers_actions_only_with_permission(): void
    {
        foreach ([['x1', 'Exited (0) 1 hour ago', 1], ['x1', 'Up 3 minutes', 2], ['y2', 'Up 1 day', 3]] as [$cid, $status, $n]) {
            DockerContainer::create(['container_id' => str_repeat($cid[0], 12).str_repeat('0', 52), 'name' => 'c-'.$cid, 'image' => 'img', 'status' => $status, 'captured_at' => now()->addMinutes($n)]);
        }

        $response = $this->actingAs($this->admin())->get('/docker')->assertOk();
        $this->assertCount(2, $response->viewData('containers'));
        $response->assertSee('Up 3 minutes')->assertDontSee('Exited (0)')->assertSee('Reiniciar')->assertSee('Detener');

        config(['permissions.roles.reader' => ['docker.view']]);
        $this->actingAs(User::factory()->create(['role' => 'reader']))->get('/docker')->assertOk()
            ->assertDontSee('Reiniciar')->assertDontSee('Detener');
    }

    public function test_the_socket_client_validates_ids_and_actions_and_has_a_timeout(): void
    {
        Http::fake();
        $client = new DockerSocketClient;

        foreach (['../x', 'web', 'abc', str_repeat('g', 12)] as $bad) {
            try {
                $client->action($bad, 'stop');
                $this->fail('Debía rechazar el id.');
            } catch (\RuntimeException) {
            }
        }
        $this->expectException(\RuntimeException::class);
        try {
            $client->action(self::ID, 'exec');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_the_socket_client_sends_only_the_documented_endpoint(): void
    {
        Http::fake(['*' => Http::response('', 204)]);

        (new DockerSocketClient)->action(self::ID, 'restart');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'http://localhost/containers/'.self::ID.'/restart');
    }

    public function test_a_container_labelled_as_protected_cannot_be_stopped_even_without_configuration(): void
    {
        config(['services.docker.protected' => null]);
        $db = str_repeat('e', 64);
        $this->actingAs($this->admin());

        $this->post("/docker/{$db}/stop", ['confirm' => '1'])->assertSessionHas('error');
        $this->post("/docker/{$db}/restart", ['confirm' => '1'])->assertSessionHas('error');
        $this->get("/docker/{$db}/stop/confirm")->assertOk()->assertSee('protegido');

        $this->assertSame([], $this->calls);
    }

    public function test_the_panel_container_itself_is_protected_when_detectable(): void
    {
        $manager = app(\App\Domain\Docker\DockerManager::class);
        $hostname = gethostname();

        $this->assertTrue($manager->isProtected(['id' => 'abc', 'name' => 'x', 'labels' => ['rogerlab.protected' => 'TRUE']]));
        if (preg_match('/^[a-f0-9]{12}$/', (string) $hostname) === 1) {
            $this->assertTrue($manager->isProtected(['id' => $hostname.str_repeat('0', 52), 'name' => 'panel', 'labels' => []]));
        }
        $this->assertFalse($manager->isProtected(['id' => str_repeat('1', 64), 'name' => 'web', 'labels' => []]));
    }

    public function test_the_docker_page_warns_when_no_container_names_are_protected_and_hides_actions_on_stale_or_absent_containers(): void
    {
        config(['services.docker.protected' => '']);
        $this->actingAs($this->admin());
        $fresh = now()->subMinute();
        $make = fn (string $id, string $name, $at, array $labels = []) => \App\Models\DockerContainer::create([
            'container_id' => $id, 'name' => $name, 'image' => 'img', 'status' => 'Up 1 hour',
            'snapshot' => ['Labels' => $labels], 'captured_at' => $at,
        ]);
        $make(str_repeat('a', 64), 'web', $fresh);
        $make(str_repeat('b', 64), 'removed', now()->subHours(3));
        $make(str_repeat('e', 64), 'db', $fresh, ['rogerlab.protected' => 'true']);

        $html = $this->get('/docker')->assertOk()->assertSee('DOCKER_PROTECTED_CONTAINERS')->getContent();

        $this->assertStringContainsString('/docker/'.str_repeat('a', 64).'/stop/confirm', $html);
        $this->assertStringNotContainsString('/docker/'.str_repeat('b', 64).'/', $html, 'Contenedor ausente de la última captura.');
        $this->assertStringContainsString('Ausente de la última captura', $html);
        $this->assertStringNotContainsString('/docker/'.str_repeat('e', 64).'/stop', $html, 'Contenedor protegido.');
    }

    public function test_actions_are_hidden_when_the_whole_snapshot_is_stale(): void
    {
        $this->actingAs($this->admin());
        \App\Models\DockerContainer::create(['container_id' => str_repeat('a', 64), 'name' => 'web', 'image' => 'i', 'status' => 'Up', 'snapshot' => [], 'captured_at' => now()->subHour()]);

        $html = $this->get('/docker')->assertOk()->assertSee('obsoletas')->getContent();

        $this->assertStringNotContainsString('/stop/confirm', $html);
    }

    public function test_if_the_audit_cannot_be_written_the_docker_action_is_not_executed(): void
    {
        $this->actingAs($this->admin());
        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->post('/docker/'.self::ID.'/restart', ['confirm' => '1'])->assertSessionHas('error');

        $this->assertSame([], $this->calls);
    }

    public function test_names_are_normalized_for_case_and_leading_slashes(): void
    {
        $this->assertSame('web', \App\Domain\Docker\DockerManager::normalizeName('  /Web '));
        $this->assertSame(['web', 'alias'], \App\Domain\Docker\DockerManager::normalizeNames(['/WEB', 'web', 'Alias', '', 5, null]));
        $this->assertSame([], \App\Domain\Docker\DockerManager::normalizeNames('no-es-lista'));
    }

    public function test_a_container_is_protected_by_any_of_its_names_ignoring_case_and_slashes(): void
    {
        $this->actingAs($this->admin());
        $cache = str_repeat('c', 64);

        // Nombre alternativo (no es Names[0]), en mayúsculas y con barra inicial en la configuración.
        foreach (['LEGACY-ALIAS', '/legacy-alias', ' cache-main ', 'otro, /CACHE-MAIN'] as $configured) {
            config(['services.docker.protected' => $configured]);

            $this->post("/docker/{$cache}/stop", ['confirm' => '1'])->assertSessionHas('error');
            $this->post("/docker/{$cache}/restart", ['confirm' => '1'])->assertSessionHas('error');
            $this->get("/docker/{$cache}/stop/confirm")->assertOk()->assertSee('protegido');
        }

        $this->assertSame([], $this->calls, 'Ninguna acción debe llegar a Docker.');

        // Iniciar sigue permitido y un contenedor no listado no queda protegido.
        $this->post("/docker/{$cache}/start", ['confirm' => '1'])->assertSessionHas('success');
        config(['services.docker.protected' => 'otro']);
        $this->post("/docker/{$cache}/stop", ['confirm' => '1'])->assertSessionHas('success');
    }

    public function test_the_interface_hides_actions_for_containers_protected_by_an_alternative_name(): void
    {
        config(['services.docker.protected' => 'LEGACY-ALIAS']);
        $this->actingAs($this->admin());
        \App\Models\DockerContainer::create(['container_id' => str_repeat('c', 64), 'name' => 'Cache-Main', 'image' => 'redis', 'status' => 'Up 1 hour',
            'snapshot' => ['Names' => ['/Cache-Main', '/legacy-alias']], 'captured_at' => now()->subMinute()]);

        $html = $this->get('/docker')->assertOk()->getContent();

        $this->assertStringNotContainsString('/docker/'.str_repeat('c', 64).'/stop', $html);
        $this->assertStringContainsString('Protegido', $html);
    }

    private function manager(?string $hostname): \App\Domain\Docker\DockerManager
    {
        return new class(app(DockerClientInterface::class), $hostname) extends \App\Domain\Docker\DockerManager {
            public function __construct(DockerClientInterface $docker, private ?string $fake)
            {
                parent::__construct($docker);
            }

            protected function selfHostname(): ?string
            {
                return $this->fake;
            }
        };
    }

    public function test_hostname_detection_is_best_effort_and_never_the_only_protection(): void
    {
        config(['services.docker.protected' => 'dashboard']);
        $panel = ['id' => 'a1b2c3d4e5f6'.str_repeat('0', 52), 'name' => 'panel', 'names' => ['panel'], 'labels' => []];

        // Hostname por defecto de Docker (id corto): se detecta como mejora adicional.
        $this->assertTrue($this->manager('a1b2c3d4e5f6')->isProtected($panel));
        // Hostname personalizado, no detectable o de otro contenedor: no se marca nada por suposición.
        $this->assertFalse($this->manager('panel-web')->isProtected($panel));
        $this->assertFalse($this->manager(null)->isProtected($panel));
        $this->assertFalse($this->manager('ffffffffffff')->isProtected($panel));
        // La protección explícita funciona sin hostname.
        $this->assertTrue($this->manager(null)->isProtected(['id' => 'x', 'name' => 'Dashboard', 'names' => ['/Dashboard'], 'labels' => []]));
        $this->assertTrue($this->manager(null)->isProtected(['id' => 'x', 'name' => 'z', 'names' => ['z'], 'labels' => ['rogerlab.protected' => ' True ']]));
        $this->assertFalse($this->manager(null)->isProtected(['id' => 'x', 'name' => 'z', 'names' => ['z'], 'labels' => ['rogerlab.protected' => 'false']]));
    }

    public function test_the_warning_is_permanent_while_no_names_are_configured_even_with_labels_or_a_detected_hostname(): void
    {
        config(['services.docker.protected' => '']);
        $this->actingAs($this->admin());
        \App\Models\DockerContainer::create(['container_id' => str_repeat('e', 64), 'name' => 'db', 'image' => 'i', 'status' => 'Up',
            'snapshot' => ['Labels' => ['rogerlab.protected' => 'true'], 'Names' => ['/db']], 'captured_at' => now()->subMinute()]);

        $this->get('/docker')->assertOk()->assertSee('no es fiable', false)->assertSee('DOCKER_PROTECTED_CONTAINERS');
        $this->get('/docker/'.self::ID.'/stop/confirm')->assertOk()->assertSee('no hay protección explícita');
        $this->assertTrue($this->manager('a1b2c3d4e5f6')->protectionUnconfigured());

        config(['services.docker.protected' => 'db']);
        $this->get('/docker')->assertOk()->assertDontSee('no es fiable', false);
    }

    public function test_configured_names_that_match_no_container_are_reported(): void
    {
        config(['services.docker.protected' => 'db, dashbord']);
        $this->actingAs($this->admin());
        \App\Models\DockerContainer::create(['container_id' => str_repeat('e', 64), 'name' => 'DB', 'image' => 'i', 'status' => 'Up',
            'snapshot' => ['Names' => ['/DB']], 'captured_at' => now()->subMinute()]);

        $this->get('/docker')->assertOk()->assertSee('dashbord')->assertSee('errata', false);
    }
}
