<?php

namespace Tests\Feature;

use App\Domain\Backup\BackupService;
use App\Domain\Locking\LockBusyException;
use App\Domain\Locking\LockUnavailableException;
use App\Domain\Locking\OperationLock;
use App\Jobs\CreateBackup;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * N-01/N-02: bloqueos que fallan cerrado y backups no concurrentes. Las pruebas "database" usan el almacén de
 * caché real sobre SQLite en memoria (migración cache_locks incluida); las marcadas "simulado" usan mocks.
 */
class LockingTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lock-test-'.uniqid();
        File::ensureDirectoryExists($this->root.'/src');
        File::ensureDirectoryExists($this->root.'/store');
        file_put_contents($this->root.'/src/a.txt', 'hola');
        config([
            'backup.storage_path' => $this->root.'/store',
            'backup.exclude' => [],
            'backup.sources' => ['files' => ['label' => 'f', 'description' => 'd', 'path' => $this->root.'/src', 'type' => 'directory']],
            'backup.projects_path' => $this->root.'/none',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function useDatabaseCache(): void
    {
        config(['cache.default' => 'database']);
        Cache::purge('database');
    }

    public function test_a_lock_is_acquired_and_a_second_attempt_is_reported_as_busy_with_the_real_database_store(): void
    {
        $this->useDatabaseCache();
        $locks = app(OperationLock::class);

        $first = $locks->acquire('k', 60);
        $this->assertDatabaseHas('cache_locks', ['key' => config('cache.prefix').'k']);

        try {
            $locks->acquire('k', 60);
            $this->fail('Debería estar ocupado.');
        } catch (LockBusyException) {
        }

        $locks->release($first);
        $locks->release($locks->acquire('k', 60));
    }

    public function test_a_missing_cache_locks_table_fails_closed_instead_of_running_unprotected(): void
    {
        $this->useDatabaseCache();
        Schema::drop('cache_locks');

        $this->expectException(LockUnavailableException::class);
        app(OperationLock::class)->acquire('k', 60);
    }

    public function test_a_store_without_lock_support_is_refused(): void
    {
        config(['cache.default' => 'null']);
        Cache::purge('null');

        $this->expectException(LockUnavailableException::class);
        app(OperationLock::class)->acquire('k', 60);
    }

    public function test_simulated_connection_failure_while_acquiring_is_translated(): void
    {
        Cache::shouldReceive('store')->andThrow(new \RuntimeException('redis caído'));

        $this->expectException(LockUnavailableException::class);
        app(OperationLock::class)->acquire('k', 60);
    }

    public function test_the_check_command_reports_working_and_broken_stores(): void
    {
        $this->artisan('ops:check-locks')->assertSuccessful();

        config(['cache.default' => 'null']);
        Cache::purge('null');
        $this->artisan('ops:check-locks')->assertFailed();
    }

    private function fakeOvh(array $extra = []): void
    {
        Http::fake($extra + [
            '*/auth/time' => Http::response('1700000000'),
            '*/vps/vps-1.vps.ovh.net/reboot' => Http::response(['id' => 1, 'state' => 'todo', 'type' => 'rebootVm']),
            '*/vps' => Http::response(['vps-1.vps.ovh.net']),
        ]);
        config(['services.ovh' => ['endpoint' => 'https://eu.api.ovh.com/1.0', 'application_key' => 'a', 'application_secret' => 's', 'consumer_key' => 'c']]);
    }

    private function reboot(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(User::factory()->admin()->create())
            ->post('/ovh/vps/vps-1.vps.ovh.net/reboot', ['confirm_name' => 'vps-1.vps.ovh.net']);
    }

    public function test_the_ovh_reboot_is_not_sent_when_the_lock_cannot_be_guaranteed_and_the_audit_is_closed_as_failed(): void
    {
        $this->useDatabaseCache();
        Schema::drop('cache_locks');
        $this->fakeOvh();

        $this->reboot()->assertSessionHas('error');

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        $this->assertSame(['attempt', 'failed'], ActivityLog::orderBy('id')->pluck('result')->all());
    }

    public function test_the_ovh_reboot_with_a_held_lock_is_refused_without_calling_ovh(): void
    {
        $this->useDatabaseCache();
        $this->fakeOvh();
        $held = app(OperationLock::class)->acquire('ovh.reboot.vps-1.vps.ovh.net', 300);

        $this->reboot()->assertSessionHas('error');

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        $this->assertSame('failed', ActivityLog::orderByDesc('id')->value('result'));
        app(OperationLock::class)->release($held);
    }

    public function test_an_unexpected_exception_after_the_audit_attempt_closes_it_as_failed(): void
    {
        $this->fakeOvh(['*/vps/vps-1.vps.ovh.net/reboot' => fn () => throw new \RuntimeException('boom interno')]);

        $this->reboot()->assertSessionHas('error');

        $logs = ActivityLog::orderBy('id')->get();
        $this->assertSame(['attempt', 'failed'], $logs->pluck('result')->all());
        $this->assertSame('RuntimeException', $logs[1]->context['error']);
        $this->assertStringNotContainsString('boom interno', json_encode($logs));
    }

    public function test_verification_does_not_run_when_the_lock_cannot_be_guaranteed(): void
    {
        $this->useDatabaseCache();
        app(BackupService::class)->create(['files'], 'ok');
        Schema::drop('cache_locks');

        $this->actingAs(User::factory()->admin()->create())->post('/backup/verify/ok.zip')->assertSessionHasErrors('backup');

        $this->assertDatabaseMissing('activity_logs', ['action' => 'backup.verify']);
    }

    public function test_a_second_backup_is_refused_while_one_is_running_and_creates_nothing(): void
    {
        $held = app(OperationLock::class)->acquire('backup.create', 60);

        try {
            app(BackupService::class)->create(['files'], 'segundo');
            $this->fail('Debería rechazarse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('en curso', $e->getMessage());
        }

        $this->assertSame([], glob($this->root.'/store/*'));
        app(OperationLock::class)->release($held);
        $this->assertFileExists(app(BackupService::class)->create(['files'], 'segundo'));
    }

    public function test_a_redelivered_job_while_the_first_still_runs_does_not_start_a_second_backup(): void
    {
        $user = User::factory()->admin()->create();
        $held = app(OperationLock::class)->acquire('backup.create', BackupService::CREATE_LOCK_SECONDS);

        try {
            (new CreateBackup(['files'], 'dup', $user->id))->handle(app(BackupService::class), app(\App\Domain\Audit\AuditLogger::class));
            $this->fail('Debería fallar sin crear nada.');
        } catch (\RuntimeException) {
        }

        $this->assertSame([], glob($this->root.'/store/*'));
        $this->assertSame(['attempt', 'failed'], ActivityLog::orderBy('id')->pluck('result')->all());
        app(OperationLock::class)->release($held);
    }

    public function test_a_failed_backup_releases_its_lock_and_leaves_no_work_files(): void
    {
        config(['backup.sources.database' => ['label' => 'db', 'description' => 'd', 'path' => null, 'type' => 'database'],
            'backup.database' => ['binary' => 'mariadb-dump', 'host' => 'h', 'port' => 3306, 'name' => 'app', 'username' => 'u', 'password' => 'p']]);
        Process::fake(fn () => Process::result('', 'error', 2));

        try {
            app(BackupService::class)->create(['database']);
            $this->fail('Debería fallar.');
        } catch (\RuntimeException) {
        }

        $this->assertSame([], glob($this->root.'/store/*'));
        app(OperationLock::class)->release(app(OperationLock::class)->acquire('backup.create', 60));
    }

    public function test_a_successful_backup_ends_with_only_the_final_zip_and_checksum_and_a_free_lock(): void
    {
        $path = app(BackupService::class)->create(['files'], 'final');

        $this->assertEqualsCanonicalizing([basename($path), basename($path).'.sha256'], array_map('basename', glob($this->root.'/store/*')));
        app(OperationLock::class)->release(app(OperationLock::class)->acquire('backup.create', 60));
    }

    public function test_timeout_retry_after_and_lock_duration_are_coherent(): void
    {
        $job = new CreateBackup([]);

        $this->assertSame(3600, $job->timeout);
        $this->assertSame(1, $job->tries);
        $this->assertTrue($job->failOnTimeout);
        $this->assertGreaterThan($job->timeout, BackupService::CREATE_LOCK_SECONDS);

        foreach (['database', 'redis', 'beanstalkd'] as $connection) {
            $this->assertGreaterThan($job->timeout, config("queue.connections.{$connection}.retry_after"), $connection);
        }
    }
}
