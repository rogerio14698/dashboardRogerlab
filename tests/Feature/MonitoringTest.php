<?php

namespace Tests\Feature;

use App\Domain\SystemMetrics\SystemMetricsCollector;
use App\Domain\SystemMetrics\SystemMetricsCollectorInterface;
use App\Domain\Uptime\UptimeCheckerInterface;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Subdomain;
use App\Models\SubdomainCheck;
use App\Models\SystemMetric;
use App\Notifications\ServerAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Fase 3: métricas reales, alertas por umbral/uptime y retención del histórico. */
class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_disks_are_measured_from_the_configured_paths(): void
    {
        config(['monitoring.disk_paths' => sys_get_temp_dir().',/ruta/que/no/existe']);

        $disks = (new SystemMetricsCollector)->collect()['disks'];

        $this->assertCount(1, $disks, 'Las rutas ilegibles se omiten en lugar de inventar valores.');
        $this->assertGreaterThan(0, $disks[0]['total_bytes']);
        $this->assertGreaterThanOrEqual(0, $disks[0]['used_percent']);
        $this->assertLessThanOrEqual(100, $disks[0]['used_percent']);
    }

    private function bindSnapshot(array $snapshot): void
    {
        $this->app->instance(SystemMetricsCollectorInterface::class, new class($snapshot) implements SystemMetricsCollectorInterface {
            public function __construct(private array $snapshot)
            {
            }

            public function collect(): array
            {
                return $this->snapshot;
            }
        });
    }

    public function test_high_memory_and_disk_usage_raise_alerts_once_and_resolve_when_normal(): void
    {
        Notification::fake();
        config(['monitoring.ram_threshold' => 90, 'monitoring.disk_threshold' => 85]);

        $this->bindSnapshot(['memory' => ['total_kb' => 1000, 'available_kb' => 50], 'disks' => [['path' => '/', 'total_bytes' => 100, 'free_bytes' => 5, 'used_percent' => 95.0]]]);
        $this->artisan('monitor:system')->assertSuccessful();
        $this->artisan('monitor:system')->assertSuccessful();

        $this->assertSame(2, Alert::whereNull('resolved_at')->count());
        Notification::assertSentOnDemandTimes(ServerAlertNotification::class, 2);

        $this->bindSnapshot(['memory' => ['total_kb' => 1000, 'available_kb' => 800], 'disks' => [['path' => '/', 'total_bytes' => 100, 'free_bytes' => 50, 'used_percent' => 50.0]]]);
        $this->artisan('monitor:system')->assertSuccessful();

        $this->assertSame(0, Alert::whereNull('resolved_at')->count());
        $this->assertSame(3, SystemMetric::count());
    }

    public function test_missing_metrics_never_raise_alerts(): void
    {
        Notification::fake();
        $this->bindSnapshot(['memory' => [], 'disks' => [], 'cpu_usage' => null]);

        $this->artisan('monitor:system')->assertSuccessful();

        $this->assertSame(0, Alert::count());
        Notification::assertNothingSent();
    }

    public function test_an_unavailable_subdomain_raises_an_alert_and_recovery_resolves_it(): void
    {
        Notification::fake();
        config(['monitoring.uptime_failure_threshold' => 1]);
        Subdomain::create(['name' => 'a.example.test', 'url' => 'https://a.example.test', 'enabled' => true]);
        $state = new \stdClass;
        $state->available = false;
        $this->app->instance(UptimeCheckerInterface::class, new class($state) implements UptimeCheckerInterface {
            public function __construct(private \stdClass $state)
            {
            }

            public function check(string $url): array
            {
                return ['status_code' => $this->state->available ? 200 : 503, 'available' => $this->state->available, 'response_time_ms' => 1, 'error' => null];
            }
        });

        $this->artisan('monitor:uptime')->assertSuccessful();
        $this->assertSame(1, Alert::whereNull('resolved_at')->where('type', 'uptime')->count());
        Notification::assertSentOnDemandTimes(ServerAlertNotification::class, 1);

        $state->available = true;
        $this->artisan('monitor:uptime')->assertSuccessful();
        $this->assertSame(0, Alert::whereNull('resolved_at')->count());
    }

    public function test_a_mail_failure_does_not_break_monitoring(): void
    {
        Notification::shouldReceive('route')->andThrow(new \RuntimeException('smtp caído'));
        $this->bindSnapshot(['memory' => ['total_kb' => 1000, 'available_kb' => 10], 'disks' => []]);

        $this->artisan('monitor:system')->assertSuccessful();

        $this->assertSame(1, Alert::count());
    }

    public function test_prune_removes_only_data_older_than_the_configured_retention(): void
    {
        config(['monitoring.retention_days' => ['system_metrics' => 10, 'activity_logs' => 0, 'alerts' => 30]]);
        SystemMetric::create(['snapshot' => [], 'captured_at' => now()->subDays(20)]);
        SystemMetric::create(['snapshot' => [], 'captured_at' => now()->subDays(2)]);
        (new ActivityLog)->forceFill(['action' => 'x', 'result' => 'success', 'created_at' => now()->subYears(5)])->save();
        Alert::create(['fingerprint' => 'a', 'type' => 't', 'severity' => 'warning', 'triggered_at' => now()->subDays(90), 'resolved_at' => now()->subDays(80)]);
        Alert::create(['fingerprint' => 'b', 'type' => 't', 'severity' => 'warning', 'triggered_at' => now()->subDays(90)]);

        $this->artisan('monitor:prune')->assertSuccessful();

        $this->assertSame(1, SystemMetric::count());
        $this->assertSame(1, ActivityLog::count(), 'Retención 0 desactiva la limpieza de la tabla.');
        $this->assertSame(['b'], Alert::pluck('fingerprint')->all(), 'Las alertas abiertas nunca se purgan.');
    }

    public function test_uptime_alerts_need_consecutive_failures_and_recovery_resolves_them(): void
    {
        Notification::fake();
        config(['monitoring.uptime_failure_threshold' => 3]);
        Subdomain::create(['name' => 'a.example.test', 'url' => 'https://a.example.test', 'enabled' => true]);
        $state = new \stdClass;
        $state->available = false;
        $this->app->instance(UptimeCheckerInterface::class, new class($state) implements UptimeCheckerInterface {
            public function __construct(private \stdClass $state)
            {
            }

            public function check(string $url): array
            {
                return ['status_code' => $this->state->available ? 200 : 503, 'available' => $this->state->available, 'response_time_ms' => 1, 'error' => null];
            }
        });

        $this->artisan('monitor:uptime');
        $this->artisan('monitor:uptime');
        $this->assertSame(0, Alert::count(), 'Dos fallos seguidos no bastan.');

        $this->artisan('monitor:uptime');
        $this->assertSame(1, Alert::whereNull('resolved_at')->count());

        $state->available = true;
        $this->artisan('monitor:uptime');
        $state->available = false;
        $this->artisan('monitor:uptime');
        $this->artisan('monitor:uptime');
        $this->assertSame(0, Alert::whereNull('resolved_at')->count(), 'Un fallo aislado tras recuperarse no reabre la alerta.');
    }

    public function test_an_open_alert_keeps_its_start_time_and_a_reopened_one_notifies_again(): void
    {
        Notification::fake();
        $service = app(\App\Domain\Alerts\AlertService::class);

        $this->travelTo(now()->startOfMinute());
        $first = $service->trigger('disk', 'warning', 'fp', ['message' => 'a']);
        $started = $first->triggered_at;

        $this->travel(5)->minutes();
        $again = $service->trigger('disk', 'critical', 'fp', ['message' => 'b']);

        $this->assertTrue($again->triggered_at->equalTo($started), 'El inicio de la alerta abierta no cambia.');
        $this->assertSame('critical', $again->severity);
        Notification::assertSentOnDemandTimes(ServerAlertNotification::class, 1);

        $service->resolve('fp');
        $this->travel(1)->minutes();
        $reopened = $service->trigger('disk', 'warning', 'fp', ['message' => 'c']);

        $this->assertTrue($reopened->triggered_at->greaterThan($started));
        Notification::assertSentOnDemandTimes(ServerAlertNotification::class, 2);
    }

    public function test_a_failed_delivery_is_not_marked_as_notified_and_retries_are_throttled(): void
    {
        Notification::shouldReceive('route')->andThrow(new \RuntimeException('smtp caído'));
        $service = app(\App\Domain\Alerts\AlertService::class);

        $alert = $service->trigger('disk', 'warning', 'fp2', ['message' => 'x']);
        $service->trigger('disk', 'warning', 'fp2', ['message' => 'x']);

        $this->assertNull($alert->fresh()->notified_at);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has('alert.notify_failed.'.sha1('fp2')), 'El reintento queda aplazado unos minutos.');
    }}
