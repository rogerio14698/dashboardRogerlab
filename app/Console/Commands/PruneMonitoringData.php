<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\DockerContainer;
use App\Models\N8nExecution;
use App\Models\SeoCheck;
use App\Models\SubdomainCheck;
use App\Models\SystemMetric;
use Illuminate\Console\Command;

class PruneMonitoringData extends Command
{
    protected $signature = 'monitor:prune';

    protected $description = 'Elimina datos históricos de monitorización más antiguos que la retención configurada';

    public function handle(): int
    {
        $targets = [
            'system_metrics' => [SystemMetric::class, 'captured_at'],
            'docker_containers' => [DockerContainer::class, 'captured_at'],
            'subdomain_checks' => [SubdomainCheck::class, 'checked_at'],
            'seo_checks' => [SeoCheck::class, 'checked_at'],
            'n8n_executions' => [N8nExecution::class, 'created_at'],
            'activity_logs' => [ActivityLog::class, 'created_at'],
        ];

        foreach ($targets as $key => [$model, $column]) {
            $days = (int) config("monitoring.retention_days.{$key}", 0);

            if ($days < 1) {
                continue;
            }

            $deleted = $this->deleteInChunks($model::query()->where($column, '<', now()->subDays($days)));
            $this->line("{$key}: {$deleted} filas eliminadas (retención {$days} días).");
        }

        $days = (int) config('monitoring.retention_days.alerts', 0);
        if ($days >= 1) {
            $deleted = $this->deleteInChunks(Alert::query()->whereNotNull('resolved_at')->where('resolved_at', '<', now()->subDays($days)));
            $this->line("alerts: {$deleted} filas eliminadas (retención {$days} días).");
        }

        return self::SUCCESS;
    }

    /** Borra por lotes para no mantener bloqueos largos en tablas grandes. */
    private function deleteInChunks($query): int
    {
        $total = 0;

        do {
            $ids = (clone $query)->limit(1000)->pluck('id');
            $total += $ids->isEmpty() ? 0 : $query->getModel()->newQuery()->whereKey($ids)->delete();
        } while ($ids->count() === 1000);

        return $total;
    }
}