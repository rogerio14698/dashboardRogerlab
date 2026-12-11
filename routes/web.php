<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseController;
use App\Http\Controllers\DockerController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\MonitoringModuleController;
use App\Http\Controllers\OvhController;
use Illuminate\Support\Facades\Route;

// Redireccion inteligente a la raiz /
Route::get('/', function () {
    return auth()->check()
    ? redirect()->route('dashboard')
    : redirect()->route('login');
});

// Login, logout y recuperacion de contrasena las registra Laravel Fortify (config/fortify.php).
// Cada ruta exige ademas el permiso semantico correspondiente (app/Domain/Authorization/Permission.php).
Route::middleware('auth')->group(function (): void {

    // Pagina de inicio: una vista sencilla que sirve como punto de entrada.
    Route::get('/dashboard', HomeController::class)->middleware('can:dashboard.view')->name('dashboard');

    //Pagina de los subdomnios y dominios del usuario de Claudflare mediante API.
    Route::get('/domains', [DomainController::class, 'index'])->middleware('can:cloudflare.view')->name('domains.index');
    // Gestión DNS: escrituras con cloudflare.manage y límite de frecuencia; el borrado exige confirmación.
    Route::middleware(['can:cloudflare.manage', 'throttle:30,1'])->group(function () {
        Route::get('/domains/{id}/edit', [DomainController::class, 'edit'])->where('id', '[a-f0-9]{32}')->name('domains.edit');
        Route::get('/domains/{id}/delete', [DomainController::class, 'confirmDelete'])->where('id', '[a-f0-9]{32}')->name('domains.confirm-delete');
        Route::post('/domains', [DomainController::class, 'store'])->name('domains.store');
        Route::put('/domains/{id}', [DomainController::class, 'update'])->where('id', '[a-f0-9]{32}')->name('domains.update');
        Route::delete('/domains/{id}', [DomainController::class, 'destroy'])->where('id', '[a-f0-9]{32}')->name('domains.destroy');
    });

    // Pagina con el resumen completo de metricas del servidor.
    Route::get('/metrics', DashboardController::class)->middleware('can:monitoring.view')->name('metrics');

    //Pagina del backup completo del sistema. Las copias pueden contener secretos: descargar, crear y subir exigen backup.manage.
    Route::get('/backup', [DashboardController::class, 'backup'])->middleware('can:backup.view')->name('backup');
    Route::post('/backup', [DashboardController::class, 'createBackup'])->middleware('can:backup.manage')->name('backup.create');
    Route::post('/backup/upload', [DashboardController::class, 'uploadBackup'])->middleware('can:backup.manage')->name('backup.upload');
    Route::post('/backup/verify/{backup}', [DashboardController::class, 'verifyBackup'])->middleware(['can:backup.manage', 'throttle:10,1'])->name('backup.verify');
    Route::get('/backup/download/{backup}', [DashboardController::class, 'downloadBackup'])->middleware('can:backup.manage')->name('backup.download');

    // Explorador de MariaDB y operaciones CRUD sobre la base y tabla seleccionadas.
    Route::get('/data-base', [DatabaseController::class, 'index'])->middleware('can:database.view')->name('database.index');
    Route::post('/data-base/row', [DatabaseController::class, 'store'])->middleware('can:database.manage')->name('database.store');
    Route::patch('/data-base/row', [DatabaseController::class, 'update'])->middleware('can:database.manage')->name('database.update');
    Route::delete('/data-base/row', [DatabaseController::class, 'destroy'])->middleware('can:database.manage')->name('database.destroy');

    // OVHcloud: consulta de VPS y servicios; el reinicio exige ovh.manage, confirmación escrita y limita la frecuencia.
    Route::get('/ovh', [OvhController::class, 'index'])->middleware('can:ovh.view')->name('ovh.index');
    Route::post('/ovh/vps/{name}/reboot', [OvhController::class, 'reboot'])->middleware(['can:ovh.manage', 'throttle:3,10'])->name('ovh.vps.reboot');

    //Rutas para los modulos de monitoreo del servidor. El permiso de cada modulo se comprueba en MonitoringModuleController.
    // Docker: acciones limitadas a start/stop/restart; confirmación en dos pasos y registro de auditoría.
    Route::get('/docker/{id}/{action}/confirm', [DockerController::class, 'confirm'])->middleware('can:docker.manage')->name('docker.container.confirm');
    Route::post('/docker/{id}/{action}', [DockerController::class, 'execute'])->middleware(['can:docker.manage', 'throttle:10,1'])->name('docker.container.action');
    Route::get('/system-metrics', MonitoringModuleController::class)->defaults('module', 'system-metrics')->name('monitoring.system-metrics');
    Route::get('/docker', MonitoringModuleController::class)->defaults('module', 'docker')->name('monitoring.docker');
    Route::get('/uptime', MonitoringModuleController::class)->defaults('module', 'uptime')->name('monitoring.uptime');
    Route::get('/seo', MonitoringModuleController::class)->defaults('module', 'seo')->name('monitoring.seo');
    Route::get('/n8n', MonitoringModuleController::class)->defaults('module', 'n8n')->name('monitoring.n8n');

    //Modulo generico siempre al final, para cualquier modulo que no tenga ruta especifica, se le pasa el nombre del modulo como parametro.
    Route::get('/{module}', MonitoringModuleController::class)->name('monitoring.module');
});
