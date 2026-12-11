<?php

namespace App\Console\Commands;

use App\Domain\Alerts\AlertService;
use App\Domain\Uptime\UptimeCheckerInterface;
use App\Models\Subdomain;
use App\Models\SubdomainCheck;
use Illuminate\Console\Command;

class CheckUptime extends Command
{
    protected $signature = 'monitor:uptime';
    protected $description = 'Check configured subdomains over HTTP.';

    public function handle(UptimeCheckerInterface $checker, AlertService $alerts): int
    {
        Subdomain::where('enabled', true)->each(function (Subdomain $subdomain) use ($checker, $alerts): void {
            $result = $checker->check($subdomain->url);
            SubdomainCheck::create(array_merge(['subdomain_id' => $subdomain->id, 'checked_at' => now()], $result));

            $fingerprint = 'uptime:'.$subdomain->id;
            if ($result['available'] ?? false) {
                $alerts->resolve($fingerprint);

                return;
            }

            // Una caída aislada no alerta: hacen falta N comprobaciones consecutivas fallidas.
            $threshold = max(1, (int) config('monitoring.uptime_failure_threshold', 3));
            $recent = SubdomainCheck::where('subdomain_id', $subdomain->id)->orderByDesc('id')->limit($threshold)->pluck('available');

            if ($recent->count() === $threshold && $recent->every(fn ($available): bool => ! $available)) {
                $alerts->trigger('uptime', 'critical', $fingerprint, [
                    'message' => "{$subdomain->name} no responde correctamente ($threshold comprobaciones consecutivas).",
                    'status_code' => $result['status_code'] ?? null,
                ]);
            }
        });

        return self::SUCCESS;
    }
}