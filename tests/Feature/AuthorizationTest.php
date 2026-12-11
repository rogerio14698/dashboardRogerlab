<?php

namespace Tests\Feature;

use App\Domain\Authorization\Permission;
use App\Jobs\CreateBackup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function protectedOperations(): array
    {
        return [
            'dashboard' => ['GET', '/dashboard'],
            'metrics' => ['GET', '/metrics'],
            'system metrics' => ['GET', '/system-metrics'],
            'uptime' => ['GET', '/uptime'],
            'docker' => ['GET', '/docker'],
            'seo' => ['GET', '/seo'],
            'n8n' => ['GET', '/n8n'],
            'domains' => ['GET', '/domains'],
            'backup page' => ['GET', '/backup'],
            'backup create' => ['POST', '/backup'],
            'backup upload' => ['POST', '/backup/upload'],
            'backup download' => ['GET', '/backup/download/rogerlab.zip'],
            'database browse' => ['GET', '/data-base'],
            'database insert' => ['POST', '/data-base/row'],
            'database update' => ['PATCH', '/data-base/row'],
            'database delete' => ['DELETE', '/data-base/row'],
        ];
    }

    #[DataProvider('protectedOperations')]
    public function test_guests_are_redirected_to_login(string $method, string $uri): void
    {
        $this->call($method, $uri)->assertRedirect(route('login'));
    }

    #[DataProvider('protectedOperations')]
    public function test_authenticated_users_without_a_role_are_forbidden(string $method, string $uri): void
    {
        $this->actingAs(User::factory()->create());

        $this->call($method, $uri)->assertForbidden();
    }

    public function test_the_administrator_reaches_the_authorized_read_modules(): void
    {
        Http::fake(['api.cloudflare.com/*' => Http::response(['result' => []])]);
        $this->actingAs(User::factory()->admin()->create());

        foreach (['/dashboard', '/metrics', '/system-metrics', '/uptime', '/docker', '/seo', '/n8n', '/domains', '/backup'] as $uri) {
            $this->get($uri)->assertOk();
        }

        $this->get('/backup')->assertSee('action="'.route('backup.create').'"', false);
    }

    public function test_the_administrator_passes_authorization_on_write_operations_and_reaches_validation(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->post('/data-base/row', [])->assertSessionHasErrors(['database', 'table', 'values']);
        $this->patch('/data-base/row', [])->assertSessionHasErrors(['database', 'table', 'values', 'primary_value']);
        $this->delete('/data-base/row', [])->assertSessionHasErrors(['database', 'table', 'primary_value']);
        $this->post('/backup', [])->assertSessionHasErrors('sources');
    }

    public function test_an_administrator_can_queue_a_backup_without_running_it(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->admin()->create());

        $this->post('/backup', ['sources' => ['env']])->assertRedirect(route('backup'));

        Queue::assertPushed(CreateBackup::class);
    }

    public function test_a_forbidden_backup_request_does_not_queue_anything(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        $this->post('/backup', ['sources' => ['env']])->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_the_removed_content_manager_exposes_no_functionality(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/gestor-contenido')->assertNotFound();
        foreach (['/gestor-contenido', '/gestor-contenido/connect', '/gestor-contenido/save-row', '/gestor-contenido/delete-web'] as $uri) {
            $this->post($uri)->assertStatus(in_array($uri, ['/gestor-contenido'], true) ? 405 : 404);
        }
        $this->assertFalse(Route::has('gestor-contenido'));
        $this->assertFalse(Gate::has('content.view'));
        $this->assertFalse(Gate::has('content.manage'));
    }

    public function test_permissions_are_granted_by_role_and_each_operation_checks_its_own_permission(): void
    {
        config(['permissions.roles.monitor' => [
            Permission::DashboardView->value,
            Permission::MonitoringView->value,
            Permission::BackupView->value,
        ]]);
        $this->actingAs(User::factory()->create(['role' => 'monitor']));

        $this->get('/dashboard')->assertOk();
        $this->get('/metrics')->assertOk();
        $this->get('/backup')->assertOk();
        $this->get('/docker')->assertForbidden();
        $this->get('/domains')->assertForbidden();
        $this->get('/backup/download/rogerlab.zip')->assertForbidden();
        $this->post('/backup', ['sources' => ['env']])->assertForbidden();
        $this->post('/data-base/row', [])->assertForbidden();
    }

    public function test_hidden_buttons_are_not_the_only_protection_for_backup_forms(): void
    {
        config(['permissions.roles.monitor' => [Permission::BackupView->value]]);
        $this->actingAs(User::factory()->create(['role' => 'monitor']));

        $this->get('/backup')->assertOk()
            ->assertDontSee('name="sources[]"', false)
            ->assertDontSee('name="backup_file"', false)
            ->assertDontSee('backup/download', false);
    }

    public function test_unknown_modules_return_not_found_for_the_administrator(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/no-existe')->assertNotFound();
    }
}
