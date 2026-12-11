<?php

namespace App\Http\Controllers;

use App\Domain\Authorization\Permission;
use App\Domain\Docker\DockerManager;
use App\Models\DockerContainer;
use App\Models\N8nExecution;
use App\Models\SeoCheck;
use App\Models\SystemMetric;
use App\Models\SubdomainCheck;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

class MonitoringModuleController extends Controller
{
    private const DOCKER_SNAPSHOT_MAX_AGE_MINUTES = 15;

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
            'docker' => $this->dockerProps(),
            'seo' => ['checks' => SeoCheck::query()->with('subdomain:id,name')->latest('checked_at')->limit(100)->get()],
            'uptime' => ['checks' => SubdomainCheck::query()->with('subdomain:id,name,url')->latest('checked_at')->limit(100)->get()],
            'n8n' => ['executions' => N8nExecution::query()->latest('started_at')->limit(50)->get()],
            default => [],
        };

        return view('dashboard.modules.show', [...$props, 'module' => $module]);
    }

    /**
     * Última captura de cada contenedor. Solo se ofrecen acciones sobre los contenedores presentes en la captura
     * más reciente y siempre que esta no esté obsoleta; el servidor vuelve a comprobar contra Docker al actuar.
     *
     * @return array<string, mixed>
     */
    private function dockerProps(): array
    {
        $containers = DockerContainer::query()
            ->whereIn('id', DockerContainer::query()->selectRaw('max(id)')->groupBy('container_id'))
            ->orderBy('name')->limit(100)->get();

        $latest = $containers->max('captured_at');
        $stale = $latest === null || $latest->lt(now()->subMinutes(self::DOCKER_SNAPSHOT_MAX_AGE_MINUTES));
        $manager = app(DockerManager::class);

        $states = $containers->mapWithKeys(fn (DockerContainer $container): array => [$container->container_id => [
            // Los contenedores de una misma captura se guardan con segundos de diferencia.
            'current' => ! $stale && $container->captured_at->gte($latest->copy()->subMinutes(2)),
            'protected' => $manager->isProtected([
                'id' => (string) $container->container_id,
                'name' => (string) $container->name,
                'names' => DockerManager::normalizeNames(data_get($container->snapshot, 'Names', [])),
                'labels' => is_array(data_get($container->snapshot, 'Labels')) ? data_get($container->snapshot, 'Labels') : [],
            ]),
        ]])->all();

        return [
            'containers' => $containers,
            'dockerStates' => $states,
            'dockerStale' => $stale,
            'dockerProtectionUnset' => $manager->protectionUnconfigured(),
            // Nombres configurados que no coinciden con ningún contenedor capturado (posible errata).
            'dockerProtectionUnmatched' => $stale ? [] : $manager->unmatchedProtectedNames(
                $containers->map(fn (DockerContainer $c): array => array_merge(DockerManager::normalizeNames(data_get($c->snapshot, 'Names', [])), [DockerManager::normalizeName((string) $c->name)]))
            ),
        ];
    }
}
