<?php

namespace App\Domain\Alerts;

/** Convierte una captura de métricas en alertas de RAM y disco (y las resuelve cuando se normalizan). */
class ThresholdEvaluator
{
    public function __construct(private readonly AlertService $alerts)
    {
    }

    public function evaluate(array $snapshot): void
    {
        $total = data_get($snapshot, 'memory.total_kb');
        $available = data_get($snapshot, 'memory.available_kb');

        if ($total && $available !== null) {
            $used = round((1 - $available / $total) * 100, 1);
            $this->check('memory', 'ram', $used, (float) config('monitoring.ram_threshold', 90), 'Uso de memoria RAM');
        }

        foreach (data_get($snapshot, 'disks', []) as $disk) {
            $this->check('disk:'.$disk['path'], 'disk', (float) $disk['used_percent'], (float) config('monitoring.disk_threshold', 85), 'Uso de disco en '.$disk['path']);
        }
    }

    private function check(string $key, string $type, float $used, float $threshold, string $label): void
    {
        $fingerprint = "threshold:{$key}";

        if ($used >= $threshold) {
            $this->alerts->trigger($type, $used >= 97 ? 'critical' : 'warning', $fingerprint, [
                'message' => "{$label}: {$used}% (umbral {$threshold}%).",
                'used_percent' => $used,
                'threshold' => $threshold,
            ]);

            return;
        }

        $this->alerts->resolve($fingerprint);
    }
}