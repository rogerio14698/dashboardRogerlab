<?php

namespace Tests\Feature;

use App\Domain\Backup\BackupService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;
use ZipArchive;

/** Backups: sin tocar el sistema real; el volcado se simula con Process::fake y los orígenes son temporales. */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'backup-test-'.uniqid();
        File::ensureDirectoryExists($this->root.'/src');
        File::ensureDirectoryExists($this->root.'/store');
        file_put_contents($this->root.'/src/a.txt', 'hola');

        config([
            'backup.storage_path' => $this->root.'/store',
            'backup.exclude' => [],
            'backup.sources' => [
                'files' => ['label' => 'f', 'description' => 'd', 'path' => $this->root.'/src', 'type' => 'directory'],
                'database' => ['label' => 'db', 'description' => 'd', 'path' => null, 'display' => 'mariadb-dump', 'type' => 'database'],
            ],
            'backup.projects_path' => $this->root.'/none',
            'backup.database' => ['binary' => 'mariadb-dump', 'host' => 'db.local', 'port' => 3306, 'name' => 'app', 'username' => 'backup', 'password' => 'pw-secreta'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function fakeDump(): void
    {
        Process::fake(function ($process) {
            foreach ($process->command as $arg) {
                if (str_starts_with((string) $arg, '--result-file=')) {
                    file_put_contents(substr($arg, 14), "-- dump\nCREATE TABLE t (id int);\n");
                }
            }

            return Process::result('', '', 0);
        });
    }

    public function test_the_database_is_backed_up_with_a_logical_dump_and_no_shell(): void
    {
        $this->fakeDump();

        $path = app(BackupService::class)->create(['files', 'database'], 'prueba');

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $this->assertNotFalse($zip->locateName('sources/database/app.sql'));
        $this->assertNotFalse($zip->locateName('sources/files/a.txt'));
        $zip->close();

        Process::assertRan(function ($process) {
            return is_array($process->command)
                && in_array('--single-transaction', $process->command, true)
                && ! str_contains(implode(' ', $process->command), 'pw-secreta')
                && ($process->environment['MYSQL_PWD'] ?? null) === 'pw-secreta';
        });
        $this->assertSame([], glob($this->root.'/store/dump-*'), 'El volcado temporal debe borrarse.');
        $this->assertFileExists($path.'.sha256');
    }

    public function test_a_failed_dump_aborts_the_backup_without_leaving_files_or_leaking_details(): void
    {
        Process::fake(fn () => Process::result('', 'Access denied for user backup using password pw-secreta', 2));

        try {
            app(BackupService::class)->create(['database']);
            $this->fail('Debería fallar.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('pw-secreta', $e->getMessage());
        }

        $this->assertSame([], glob($this->root.'/store/*'));
    }

    public function test_the_backup_directory_is_never_included_in_an_archive(): void
    {
        config(['backup.sources.files.path' => $this->root]);
        $this->fakeDump();
        $first = app(BackupService::class)->create(['files'], 'primero');
        $second = app(BackupService::class)->create(['files'], 'segundo');

        $zip = new ZipArchive;
        $zip->open($second);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertStringNotContainsString('store/', (string) $zip->getNameIndex($i));
            $this->assertStringNotContainsString('primero', (string) $zip->getNameIndex($i));
        }
        $zip->close();
        $this->assertFileExists($first);
    }

    public function test_verification_detects_corruption_and_unknown_files(): void
    {
        $service = app(BackupService::class);
        $path = $service->create(['files'], 'ok');

        $this->assertTrue($service->verify('ok.zip')['ok']);

        file_put_contents($path, 'PK-corrupto');
        $result = $service->verify('ok.zip');
        $this->assertFalse($result['ok']);
        $this->assertFalse($result['checks']['zip_valido']);

        $this->expectException(\RuntimeException::class);
        $service->verify('../../.env');
    }

    public function test_retention_removes_old_generated_backups_but_keeps_the_newest_and_restore_points(): void
    {
        config(['backup.retention_days' => 7, 'backup.keep_last' => 2]);
        $dir = $this->root.'/store/';
        foreach (['a', 'b', 'c', 'd'] as $i => $name) {
            file_put_contents($dir.$name.'.zip', 'x');
            touch($dir.$name.'.zip', now()->subDays(30 - $i)->getTimestamp());
        }
        file_put_contents($dir.'restore-point-old.zip', 'x');
        touch($dir.'restore-point-old.zip', now()->subDays(90)->getTimestamp());

        $removed = app(BackupService::class)->prune();

        $this->assertEqualsCanonicalizing(['a.zip', 'b.zip'], $removed);
        $this->assertFileExists($dir.'c.zip');
        $this->assertFileExists($dir.'d.zip');
        $this->assertFileExists($dir.'restore-point-old.zip');
    }

    public function test_verify_route_requires_the_manage_permission_and_is_audited(): void
    {
        config(['permissions.roles.reader' => ['backup.view']]);
        $path = app(BackupService::class)->create(['files'], 'ok');

        $this->actingAs(User::factory()->create(['role' => 'reader']))->post('/backup/verify/ok.zip')->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())
            ->post('/backup/verify/ok.zip')->assertRedirect(route('backup'))->assertSessionHas('backup_verification');
        $this->assertDatabaseHas('activity_logs', ['action' => 'backup.verify', 'result' => 'success']);
        $this->post('/backup/verify/nada.zip')->assertNotFound();
        $this->assertFileExists($path);
    }

    public function test_the_backup_page_does_not_expose_the_internal_storage_path(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/backup')->assertOk()->assertDontSee(storage_path('app'))->assertSee('mariadb-dump');
    }

    public function test_work_files_are_not_backups_for_listing_download_or_retention(): void
    {
        $dir = $this->root.'/store/';
        config(['backup.retention_days' => 7, 'backup.keep_last' => 1]);
        file_put_contents($dir.'real-old.zip', 'x');
        touch($dir.'real-old.zip', now()->subDays(30)->getTimestamp());
        file_put_contents($dir.'real-new.zip', 'x');
        touch($dir.'real-new.zip', now()->subDays(20)->getTimestamp());
        file_put_contents($dir.'building-fresh.zip', 'x');
        file_put_contents($dir.'building-stale.zip', 'x');
        file_put_contents($dir.'dump-stale.sql', 'x');
        touch($dir.'building-stale.zip', now()->subDays(3)->getTimestamp());
        touch($dir.'dump-stale.sql', now()->subDays(3)->getTimestamp());
        $service = app(BackupService::class);

        $this->assertSame('building-fresh.zip' === $service->latest()['name'], false);
        $this->assertSame('real-new.zip', $service->latest()['name']);

        $removed = $service->prune();

        $this->assertEqualsCanonicalizing(['real-old.zip', 'building-stale.zip', 'dump-stale.sql'], $removed);
        $this->assertFileExists($dir.'real-new.zip');
        $this->assertFileExists($dir.'building-fresh.zip', 'Un backup en construcción reciente no se toca.');

        $this->expectException(\RuntimeException::class);
        $service->pathForDownload('building-fresh.zip');
    }

    public function test_reserved_prefixes_cannot_be_chosen_as_a_backup_name_and_the_manifest_has_no_server_paths(): void
    {
        $path = app(BackupService::class)->create(['files'], 'building-evil');

        $this->assertStringStartsWith('backup-building-evil', basename($path));
        $zip = new ZipArchive;
        $zip->open($path);
        $manifest = (string) $zip->getFromName('backup-manifest.json');
        $zip->close();
        $this->assertStringNotContainsString($this->root, $manifest);
        $this->assertStringContainsString('skipped_unreadable', $manifest);
    }

    public function test_unreadable_files_are_skipped_and_reported_instead_of_failing_the_whole_backup(): void
    {
        $secret = $this->root.'/src/locked.txt';
        file_put_contents($secret, 'x');
        @chmod($secret, 0000);
        if (is_readable($secret)) {
            @chmod($secret, 0644);
            $this->markTestSkipped('El entorno permite leer ficheros sin permisos (Windows o root).');
        }
        $service = app(BackupService::class);

        $path = $service->create(['files'], 'parcial');
        @chmod($secret, 0644);

        $this->assertSame(['sources/files/locked.txt'], $service->skippedFiles());
        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertFalse($zip->locateName('sources/files/locked.txt'));
        $this->assertNotFalse($zip->locateName('sources/files/a.txt'));
        $zip->close();
    }

    public function test_symlinks_inside_a_source_are_not_followed(): void
    {
        file_put_contents($this->root.'/outside.txt', 'fuera');
        if (! @symlink($this->root.'/outside.txt', $this->root.'/src/link.txt')) {
            $this->markTestSkipped('No se pueden crear enlaces simbólicos en este entorno.');
        }

        $path = app(BackupService::class)->create(['files'], 'enlaces');

        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertFalse($zip->locateName('sources/files/link.txt'));
        $zip->close();
    }

    public function test_the_job_audits_with_the_user_who_queued_it_and_links_attempt_and_result(): void
    {
        $user = User::factory()->admin()->create();

        (new \App\Jobs\CreateBackup(['files'], 'job', $user->id))->handle(app(BackupService::class), app(\App\Domain\Audit\AuditLogger::class));

        $logs = \App\Models\ActivityLog::orderBy('id')->get();
        $this->assertSame(['attempt', 'success'], $logs->pluck('result')->all());
        $this->assertSame([$user->id, $user->id], $logs->pluck('user_id')->all());
        $this->assertSame($logs[0]->id, $logs[1]->context['attempt_id']);
    }

    public function test_queueing_and_downloading_fail_closed_when_the_audit_is_unavailable(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $path = app(BackupService::class)->create(['files'], 'ok');
        $this->actingAs(User::factory()->admin()->create());
        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->post('/backup', ['sources' => ['files']])->assertSessionHasErrors('backup');
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
        $this->get('/backup/download/ok.zip')->assertStatus(503);
        $this->assertFileExists($path);
    }

    public function test_only_one_verification_runs_at_a_time(): void
    {
        app(BackupService::class)->create(['files'], 'ok');
        $this->actingAs(User::factory()->admin()->create());
        $lock = \Illuminate\Support\Facades\Cache::lock('backup.verify', 60);
        $this->assertTrue($lock->get());

        $this->post('/backup/verify/ok.zip')->assertSessionHasErrors('backup');

        $lock->release();
        $this->post('/backup/verify/ok.zip')->assertSessionHas('backup_verification');
    }

    public function test_uploaded_restore_points_are_stored_with_private_permissions(): void
    {
        $zipPath = $this->root.'/up.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('a.txt', 'x');
        $zip->close();

        $stored = app(BackupService::class)->storeUpload(new \Illuminate\Http\UploadedFile($zipPath, 'up.zip', 'application/zip', null, true));

        $this->assertStringContainsString('restore-point-', basename($stored));
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($stored)), -4));
        }
    }}
