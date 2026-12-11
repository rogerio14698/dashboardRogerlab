<?php

namespace App\Http\Controllers;

use App\Domain\Authorization\Permission;
use App\Models\DockerContainer;
use App\Models\N8nExecution;
use App\Models\SeoCheck;
use App\Models\SystemMetric;
use App\Models\SubdomainCheck;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

class MonitoringModuleController extends Controller
{
    /** Permiso necesario para ver cada módulo. */
    private const PERMISSIONS = [
        'system-metrics' => Permission::MonitoringView,
        'uptime' => Permission::MonitoringView,
        'docker' => Permission::DockerView,
        'seo' => Permission::SeoView,
        'n8n' => Permission::N8nView,
    ];

    public function __invoke(string $module): View
    {
        abort_unless(array_key_exists($module, self::PERMISSIONS), 404);
        Gate::authorize(self::PERMISSIONS[$module]->value);

        $props = match ($module) {
            'system-metrics' => ['metric' => SystemMetric::query()->latest('captured_at')->first()],
            'docker' => ['containers' => DockerContainer::query()->latest('captured_at')->limit(100)->get()],
            'seo' => ['checks' => SeoCheck::query()->with('subdomain:id,name')->latest('checked_at')->limit(100)->get()],
            'uptime' => ['checks' => SubdomainCheck::query()->with('subdomain:id,name,url')->latest('checked_at')->limit(100)->get()],
            'n8n' => ['executions' => N8nExecution::query()->latest('started_at')->limit(50)->get()],
            default => [],
        };

        return view('dashboard.modules.show', [...$props, 'module' => $module]);
    }
}
