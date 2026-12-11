<?php

namespace App\Console\Commands;

use App\Domain\Alerts\ThresholdEvaluator;
use App\Domain\SystemMetrics\SystemMetricsCollectorInterface;
use App\Models\SystemMetric;
use Illuminate\Console\Command;

class CollectSystemMetrics extends Command
{
    protected $signature = 'monitor:system';
    protected $description = 'Capture a host metrics snapshot.';

    public function handle(SystemMetricsCollectorInterface $collector, ThresholdEvaluator $thresholds): int
    {
        $snapshot = $collector->collect();
        SystemMetric::create(['snapshot' => $snapshot, 'captured_at' => now()]);
        $thresholds->evaluate($snapshot);

        return self::SUCCESS;
    }
}