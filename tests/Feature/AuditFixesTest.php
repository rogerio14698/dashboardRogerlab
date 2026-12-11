<?php

namespace Tests\Feature;

use App\Models\Subdomain;
use App\Models\SubdomainCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** D5: correcciones de la auditoría manual (SQLite en memoria; las integraciones externas se simulan con Http::fake). */
class AuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-secreto-de-prueba-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
    }

    private function configureCloudflare(): void
    {
        config(['services.cloudflare.api_token' => self::TOKEN, 'services.cloudflare.zone_id' => 'zona123']);
    }

    public function test_cloudflare_not_configured_shows_a_notice_and_makes_no_request(): void
    {
        Http::fake();
        config(['services.cloudflare.api_token' => '', 'services.cloudflare.zone_id' => null]);

        $this->get('/domains')->assertOk()
            ->assertSee('no está configurada')
            ->assertSee('No se han podido cargar los registros.');

        Http::assertNothingSent();
    }

    public function test_cloudflare_records_are_listed_with_a_bearer_token_that_is_never_shown(): void
    {
        $this->configureCloudflare();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            ['id' => '1', 'name' => 'a.example.test', 'type' => 'A', 'content' => '203.0.113.5', 'proxied' => true, 'created_on' => 'x'],
            ['id' => '2', 'name' => 'txt.example.test', 'type' => 'TXT', 'content' => 'v=spf1', 'proxied' => false, 'created_on' => 'x'],
        ]])]);

        $this->get('/domains')->assertOk()
            ->assertSee('a.example.test')->assertSee('txt.example.test')
            ->assertDontSee(self::TOKEN)->assertDontSee('Cloudflare ha respondido');

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
            && str_contains($request->url(), '/zones/zona123/dns_records'));
    }

    public function test_a_cloudflare_error_response_is_reported_instead_of_an_empty_list(): void
    {
        $this->configureCloudflare();
        Http::fake(['api.cloudflare.com/*' => Http::response(['errors' => [['message' => 'detalle interno']]], 403)]);

        $this->get('/domains')->assertOk()
            ->assertSee('HTTP 403')
            ->assertSee('detalle interno')
            ->assertDontSee('No hay registros DNS disponibles.');
    }

    public function test_cloudflare_being_unreachable_does_not_break_the_page(): void
    {
        $this->configureCloudflare();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timeout'));

        $this->get('/domains')->assertOk()
            ->assertSee('No se ha podido conectar con Cloudflare.')
            ->assertDontSee('cURL error')
            ->assertDontSee(self::TOKEN);
    }

    public function test_downloading_a_missing_or_invalid_backup_returns_404_not_500(): void
    {
        foreach (['no-existe.zip', 'notas.txt', '..%2F..%2F.env'] as $name) {
            $this->get('/backup/download/'.$name)->assertNotFound();
        }
    }

    public function test_an_existing_backup_is_still_downloadable(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'backups-test-'.uniqid();
        File::ensureDirectoryExists($dir);
        file_put_contents($dir.'/prueba.zip', 'PK');
        config(['backup.storage_path' => $dir]);

        try {
            $this->get('/backup/download/prueba.zip')->assertOk()->assertHeader('content-type', 'application/zip');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_metrics_shows_only_the_latest_check_of_each_subdomain_with_a_single_query(): void
    {
        $a = Subdomain::create(['name' => 'a.example.test', 'url' => 'https://a.example.test', 'enabled' => true]);
        $b = Subdomain::create(['name' => 'b.example.test', 'url' => 'https://b.example.test', 'enabled' => true]);
        foreach ([[$a, 500, '2026-01-01 10:00:00'], [$a, 200, '2026-01-01 11:00:00'], [$b, 404, '2026-01-01 09:00:00'], [$b, 503, '2026-01-01 12:00:00']] as [$sub, $code, $at]) {
            SubdomainCheck::create(['subdomain_id' => $sub->id, 'status_code' => $code, 'available' => $code === 200, 'response_time_ms' => 1, 'checked_at' => $at]);
        }
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        $response = $this->get('/metrics')->assertOk();

        $uptime = $response->viewData('uptime');
        $this->assertCount(2, $uptime);
        $this->assertEqualsCanonicalizing([200, 503], $uptime->pluck('status_code')->all());
        $this->assertCount(1, array_filter($queries, fn ($sql) => str_contains($sql, 'from "subdomain_checks"') || str_contains($sql, 'from `subdomain_checks`')));
    }

    public function test_pages_no_longer_offer_actions_that_do_nothing(): void
    {
        foreach (['/dashboard', '/metrics'] as $uri) {
            $this->get($uri)->assertOk()->assertDontSee('href="#"', false);
        }
        $this->get('/dashboard')->assertSee(route('backup'), false);
    }
}
