<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\AuditUnavailableException;
use App\Domain\Backup\BackupService;
use App\Domain\Integrations\IntegrationException;
use App\Jobs\CreateBackup;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** N-08: cierre fiable del resultado de auditoría (SQLite en memoria; sin servicios externos). */
class AuditClosureTest extends TestCase
{
    use RefreshDatabase;

    private function audit(): AuditLogger
    {
        return app(AuditLogger::class);
    }

    public function test_an_expected_exception_closes_the_attempt_as_failed_and_is_rethrown_intact(): void
    {
        $original = new IntegrationException('X', 'Servicio caído', 503);

        try {
            $this->audit()->perform('a.b', 't', [], fn () => throw $original);
            $this->fail('Debe relanzar.');
        } catch (IntegrationException $caught) {
            $this->assertSame($original, $caught);
        }

        $logs = ActivityLog::orderBy('id')->get();
        $this->assertSame(['attempt', 'failed'], $logs->pluck('result')->all());
        $this->assertSame($logs[0]->id, $logs[1]->context['attempt_id']);
        $this->assertSame(503, $logs[1]->context['status']);
    }

    public function test_an_unexpected_exception_is_closed_without_leaking_its_message_and_is_rethrown_intact(): void
    {
        $original = new \RuntimeException('conexión con token-secreto-123 en /srv/interno');

        try {
            $this->audit()->perform('a.b', 't', ['api_token' => 'token-secreto-123'], fn () => throw $original);
            $this->fail('Debe relanzar.');
        } catch (\RuntimeException $caught) {
            $this->assertSame($original, $caught);
        }

        $json = json_encode(ActivityLog::all());
        $this->assertSame(['attempt', 'failed'], ActivityLog::orderBy('id')->pluck('result')->all());
        $this->assertStringContainsString('RuntimeException', $json);
        $this->assertStringNotContainsString('token-secreto-123', $json);
        $this->assertStringNotContainsString('/srv/interno', $json);
    }

    public function test_the_operation_is_not_executed_when_the_initial_record_fails(): void
    {
        Schema::drop('activity_logs');
        $executed = false;

        try {
            $this->audit()->perform('a.b', 't', [], function () use (&$executed) {
                $executed = true;
            });
            $this->fail('Debe cancelar.');
        } catch (AuditUnavailableException) {
        }

        $this->assertFalse($executed);
    }

    public function test_a_successful_operation_writes_exactly_one_result(): void
    {
        $result = $this->audit()->perform('a.b', 't', [], fn () => 'hecho', fn ($r) => ['nuevo', ['valor' => $r]]);

        $this->assertSame('hecho', $result);
        $logs = ActivityLog::orderBy('id')->get();
        $this->assertSame(['attempt', 'success'], $logs->pluck('result')->all());
        $this->assertSame('nuevo', $logs[1]->target);
    }

    public function test_if_the_result_cannot_be_recorded_the_operation_result_is_kept_a_critical_log_is_left_and_the_orphan_is_detectable(): void
    {
        Log::spy();
        ActivityLog::creating(function (ActivityLog $log) {
            if ($log->result === 'success') {
                throw new \RuntimeException('BD caída');
            }
        });

        $result = $this->audit()->perform('a.b', 't', [], fn () => 'hecho');

        $this->assertSame('hecho', $result, 'La operación ya ocurrió: el resultado no se pierde.');
        Log::shouldHaveReceived('critical')->once();
        $this->assertSame(['attempt'], ActivityLog::pluck('result')->all());

        $this->assertCount(0, $this->audit()->orphanedAttempts(10), 'Un intento reciente aún no es huérfano.');
        $this->travel(20)->minutes();
        $this->assertCount(1, $this->audit()->orphanedAttempts(10));
        $this->artisan('audit:orphans')->assertFailed();
    }

    public function test_closed_attempts_are_not_reported_as_orphans(): void
    {
        $this->audit()->perform('a.b', 't', [], fn () => 1);
        try {
            $this->audit()->perform('a.c', 't', [], fn () => throw new \RuntimeException('x'));
        } catch (\RuntimeException) {
        }
        $this->travel(20)->minutes();

        $this->assertCount(0, $this->audit()->orphanedAttempts(10));
        $this->artisan('audit:orphans')->assertSuccessful();
    }

    public function test_an_unexpected_exception_in_a_cloudflare_write_is_closed_and_reported_generically(): void
    {
        config(['services.cloudflare.api_token' => 't', 'services.cloudflare.zone_id' => 'aaaabbbbccccddddeeeeffff00001111', 'services.cloudflare.allowed_zones' => null]);
        Http::fake([
            'api.cloudflare.com/client/v4/zones/*/dns_records*' => fn () => throw new \LogicException('detalle interno'),
            'api.cloudflare.com/client/v4/zones/*' => Http::response(['success' => true, 'result' => ['name' => 'example.test']]),
        ]);
        $this->actingAs(User::factory()->admin()->create());

        $this->post('/domains', ['zone' => 'aaaabbbbccccddddeeeeffff00001111', 'type' => 'A', 'name' => 'www', 'content' => '203.0.113.7', 'ttl' => 300])
            ->assertSessionHas('error', 'La operación ha fallado por un error inesperado. Revisa el registro de la aplicación.');

        $this->assertSame(['attempt', 'failed'], ActivityLog::orderBy('id')->pluck('result')->all());
        $this->assertStringNotContainsString('detalle interno', json_encode(ActivityLog::all()));
    }

    public function test_a_failing_backup_job_closes_the_audit_and_propagates_the_exception_to_the_queue(): void
    {
        $user = User::factory()->admin()->create();

        try {
            (new CreateBackup(['no-existe'], 'x', $user->id))->handle(app(BackupService::class), $this->audit());
            $this->fail('La cola debe ver la excepción.');
        } catch (\RuntimeException) {
        }

        $logs = ActivityLog::orderBy('id')->get();
        $this->assertSame(['attempt', 'failed'], $logs->pluck('result')->all());
        $this->assertSame([$user->id, $user->id], $logs->pluck('user_id')->all());
    }

    public function test_the_job_does_not_run_when_the_initial_record_fails(): void
    {
        Schema::drop('activity_logs');

        $this->expectException(AuditUnavailableException::class);
        (new CreateBackup(['files']))->handle(app(BackupService::class), $this->audit());
    }
}