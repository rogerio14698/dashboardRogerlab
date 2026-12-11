<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\AuditUnavailableException;
use App\Domain\Backup\BackupService;
use App\Domain\Locking\LockBusyException;
use App\Domain\Locking\LockUnavailableException;
use App\Domain\Locking\OperationLock;
use App\Jobs\CreateBackup;
use App\Models\Alert;
use App\Models\DockerContainer;
use App\Models\N8nExecution;
use App\Models\SeoCheck;
use App\Models\SubdomainCheck;
use App\Models\SystemMetric;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DashboardController extends Controller
{
    public function backup(BackupService $backupService): View
    {
        return view('dashboard.backup', [
            'serverIp' => config('monitoring.server_ip'),
            'updatedAt' => now()->toIso8601String(),
            'sources' => $backupService->sources(),
            'projectEnvSources' => $backupService->projectEnvSources(),
            'latestBackup' => $backupService->latest(),
            'driveReady' => filled(config('backup.google_drive.refresh_token')) && filled(config('backup.google_drive.folder_id')),
        ]);
    }

    public function createBackup(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'sources' => ['required', 'array', 'min:1'],
            'sources.*' => ['string', 'distinct'],
            'name' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9 _-]+$/'],
        ]);

        try {
            $audit->perform(
                'backup.queue', $validated['name'] ?? null, ['sources' => $validated['sources']],
                fn () => CreateBackup::dispatch($validated['sources'], $validated['name'] ?? null, $request->user()?->id),
                failureContext: ['sources' => $validated['sources']],
            );
        } catch (AuditUnavailableException $exception) {
            return back()->withErrors(['backup' => $exception->getMessage()]);
        }

        return redirect()->route('backup')->with('backup_queued', true);
    }

    public function uploadBackup(Request $request, BackupService $backupService, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'backup_file' => ['required', 'file', 'max:4194304'],
        ]);

        try {
            $stored = $backupService->storeUpload($validated['backup_file']);
        } catch (\Throwable $exception) {
            report($exception);
            $audit->record('backup.upload', null, AuditLogger::FAILED);

            return back()->withErrors(['upload' => 'El archivo no es un ZIP valido.']);
        }

        $audit->record('backup.upload', basename($stored), AuditLogger::SUCCESS);

        return redirect()->route('backup')->with('backup_uploaded', true);
    }

    public function downloadBackup(string $backup, BackupService $backupService, AuditLogger $audit): BinaryFileResponse
    {
        try {
            $path = $backupService->pathForDownload($backup);
        } catch (\RuntimeException) {
            abort(404, 'El backup solicitado no existe.');
        }

        // Los backups pueden contener secretos: sin auditoría previa no se entrega el archivo.
        try {
            return $audit->perform(
                'backup.download', $backup, [],
                fn (): BinaryFileResponse => response()->download($path, $backup, ['Content-Type' => 'application/zip']),
            );
        } catch (AuditUnavailableException) {
            abort(503, 'No se puede registrar la auditoría: la descarga se ha cancelado.');
        }
    }

    public function verifyBackup(string $backup, BackupService $backupService, AuditLogger $audit, OperationLock $locks): RedirectResponse
    {
        // Solo una verificación a la vez: calcular el SHA-256 de un backup grande es costoso.
        try {
            $lock = $locks->acquire('backup.verify', 900);
        } catch (LockBusyException) {
            return redirect()->route('backup')->withErrors(['backup' => 'Ya hay una verificación en curso. Inténtalo de nuevo en unos minutos.']);
        } catch (LockUnavailableException) {
            // Falla cerrado: sin bloqueo no se lanza una verificación pesada.
            return redirect()->route('backup')->withErrors(['backup' => 'No se puede garantizar que no haya otra verificación en curso (bloqueo no disponible). No se ha verificado nada.']);
        }

        try {
            @set_time_limit(600);
            $result = $backupService->verify($backup);
        } catch (\RuntimeException) {
            abort(404, 'El backup solicitado no existe.');
        } finally {
            $locks->release($lock);
        }

        $audit->record('backup.verify', $backup, $result['ok'] ? AuditLogger::SUCCESS : AuditLogger::FAILED, ['checks' => $result['checks']]);

        return redirect()->route('backup')->with('backup_verification', ['name' => $backup] + $result);
    }

    public function __invoke(): View
    {
        // Última comprobación de cada subdominio, resuelta en la consulta (los ids crecen con el tiempo).
        $latestUptime = SubdomainCheck::query()
            ->with('subdomain:id,name,url')
            ->whereIn('id', SubdomainCheck::query()->selectRaw('max(id)')->groupBy('subdomain_id'))
            ->latest('checked_at')
            ->get();

        return view('dashboard.metrics', [
            
            'serverIp' => config('monitoring.server_ip'),
            'metrics' => SystemMetric::query()->latest('captured_at')->first(),
            'containers' => DockerContainer::query()->latest('captured_at')->limit(20)->get(),
            'uptime' => $latestUptime,
            'executions' => N8nExecution::query()->latest('started_at')->limit(10)->get(),
            'seo' => SeoCheck::query()->with('subdomain:id,name')->latest('checked_at')->limit(10)->get(),
            'alerts' => Alert::query()->whereNull('resolved_at')->latest('triggered_at')->limit(10)->get(),
            'updatedAt' => now()->toIso8601String(),
        ]);
    }
}
