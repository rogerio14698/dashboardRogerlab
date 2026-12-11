<?php

namespace App\Domain\SystemMetrics;

/** Métricas reales del host (Linux). Lo que no se puede leer se devuelve como null/vacío, nunca como cero ficticio. */
class SystemMetricsCollector implements SystemMetricsCollectorInterface
{
    public function collect(): array
    {
        $load = function_exists('sys_getloadavg') ? \sys_getloadavg() : [null, null, null];
        $memory = $this->readMemory();

        return [
            'cpu_usage' => $this->readCpuUsage(),
            'load_1m' => $load[0] ?? null,
            'load_5m' => $load[1] ?? null,
            'load_15m' => $load[2] ?? null,
            'memory' => $memory,
            'disks' => $this->readDisks(),
            'network' => [],
        ];
    }

    /** @return list<array{path: string, total_bytes: int, free_bytes: int, used_percent: float}> */
    private function readDisks(): array
    {
        $disks = [];

        foreach (array_filter(array_map('trim', explode(',', (string) config('monitoring.disk_paths', '/')))) as $path) {
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);

            if ($total === false || $free === false || $total <= 0) {
                continue;
            }

            $disks[] = [
                'path' => $path,
                'total_bytes' => (int) $total,
                'free_bytes' => (int) $free,
                'used_percent' => round((1 - $free / $total) * 100, 1),
            ];
        }

        return $disks;
    }

    /** Porcentaje de CPU entre dos lecturas de /proc/stat separadas 200 ms; null si no hay procfs. */
    private function readCpuUsage(): ?float
    {
        $first = $this->readCpuTimes();
        if ($first === null) {
            return null;
        }

        usleep(200_000);
        $second = $this->readCpuTimes();
        if ($second === null) {
            return null;
        }

        $total = $second['total'] - $first['total'];

        return $total > 0 ? round((1 - ($second['idle'] - $first['idle']) / $total) * 100, 1) : null;
    }

    /** @return array{total: int, idle: int}|null */
    private function readCpuTimes(): ?array
    {
        $line = @file('/proc/stat', FILE_IGNORE_NEW_LINES)[0] ?? null;

        if (! is_string($line) || ! str_starts_with($line, 'cpu ')) {
            return null;
        }

        $values = array_map('intval', preg_split('/\s+/', trim(substr($line, 4))) ?: []);

        return count($values) >= 5 ? ['total' => array_sum($values), 'idle' => $values[3] + $values[4]] : null;
    }

    /** Linux procfs is intentionally isolated here so tests can replace this adapter. */
    private function readMemory(): array
    {
        $contents = @file_get_contents('/proc/meminfo');
        if ($contents === false) {
            return [];
        }

        preg_match_all('/^(MemTotal|MemAvailable):\s+(\d+)\s+kB$/m', $contents, $matches);
        $values = array_combine($matches[1] ?? [], array_map('intval', $matches[2] ?? []));

        return [
            'total_kb' => $values['MemTotal'] ?? null,
            'available_kb' => $values['MemAvailable'] ?? null,
        ];
    }
}