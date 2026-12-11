<?php

namespace Tests\Feature;

use App\Domain\Database\DatabaseAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * El listado de bases se simula porque `SHOW DATABASES` no existe en SQLite (entorno de pruebas).
 * Estas pruebas validan la regla de bloqueo y que se aplique antes de cualquier consulta sobre
 * la base protegida; no validan el comportamiento SQL específico de MariaDB.
 */
class DatabaseExplorerProtectionTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $queries = [];

    private function dashboardDatabase(): string
    {
        return DB::connection()->getDatabaseName();
    }

    private function fakeServerDatabases(array $extra = []): void
    {
        $names = [
            $this->dashboardDatabase(), 'information_schema', 'performance_schema', 'mysql', 'sys',
            'proyecto_a', 'Proyecto_B', ...$extra,
        ];

        $this->app->instance(DatabaseAccess::class, new class($names) extends DatabaseAccess {
            public function __construct(private array $names)
            {
            }

            protected function all(): array
            {
                return $this->names;
            }
        });
    }

    private function trackQueries(): void
    {
        DB::listen(fn ($query) => $this->queries[] = $query->sql);
    }

    private function queriesTouching(string $needle): array
    {
        return array_values(array_filter($this->queries, fn (string $sql) => stripos($sql, $needle) !== false));
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    public function test_the_dashboard_database_is_taken_from_the_active_connection(): void
    {
        $this->assertContains(strtolower(DB::connection()->getDatabaseName()), (new DatabaseAccess)->blocked());
    }

    public function test_the_comparison_ignores_letter_case(): void
    {
        $access = new class extends DatabaseAccess {
            protected function dashboardDatabase(): string
            {
                return 'Rogerlab_Dash';
            }
        };

        foreach (['INFORMATION_SCHEMA', 'Mysql', 'SYS', 'Performance_Schema', 'ROGERLAB_DASH', 'rogerlab_dash'] as $name) {
            $this->assertTrue($access->isBlocked($name), $name);
        }
        $this->assertFalse($access->isBlocked('rogerlab_dash_2'));
    }

    public function test_the_listing_excludes_the_dashboard_database_and_the_four_system_schemas(): void
    {
        $this->fakeServerDatabases();
        $this->actingAs($this->admin());

        $this->get('/data-base')->assertOk()
            ->assertViewHas('databases', ['proyecto_a', 'Proyecto_B']);
    }

    public function test_a_manipulated_get_for_the_dashboard_database_returns_404_without_querying_it(): void
    {
        $this->fakeServerDatabases();
        $this->actingAs($this->admin());
        $dashboard = $this->dashboardDatabase();
        $this->trackQueries();

        $this->get('/data-base?'.http_build_query(['database' => $dashboard]))->assertNotFound();
        $this->get('/data-base?'.http_build_query(['database' => strtoupper($dashboard), 'table' => 'users']))->assertNotFound();
        $this->get('/data-base?database=information_schema&table=tables')->assertNotFound();

        $this->assertSame([], $this->queriesTouching('users'));
        $this->assertSame([], $this->queriesTouching('SHOW TABLES'));
        $this->assertSame([], $this->queriesTouching('DESCRIBE'));
    }

    public function test_post_patch_and_delete_cannot_operate_on_the_dashboard_database(): void
    {
        $this->fakeServerDatabases();
        $admin = $this->admin();
        $this->actingAs($admin);
        $payload = ['database' => $this->dashboardDatabase(), 'table' => 'users', 'values' => ['role' => 'admin'], 'primary_value' => '1'];
        $this->trackQueries();

        $this->post('/data-base/row', $payload)->assertNotFound();
        $this->patch('/data-base/row', $payload)->assertNotFound();
        $this->delete('/data-base/row', $payload)->assertNotFound();

        foreach (['insert into', 'update', 'delete from', 'SHOW TABLES', 'DESCRIBE'] as $statement) {
            $this->assertSame([], $this->queriesTouching($statement), $statement);
        }
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => 'admin']);
    }

    public function test_external_databases_remain_available_and_selectable_by_name(): void
    {
        $this->fakeServerDatabases();
        $access = new DatabaseAccess;

        $this->assertFalse($access->isBlocked('proyecto_a'));
        $this->assertFalse($access->isBlocked('Proyecto_B'));
        $this->actingAs($this->admin());
        $this->get('/data-base')->assertOk()->assertSee('proyecto_a')->assertSee('Proyecto_B')
            ->assertDontSee('information_schema');
    }

    public function test_blocking_is_by_database_and_never_by_table_name(): void
    {
        $this->fakeServerDatabases();
        $access = new DatabaseAccess;

        $this->assertSame([], array_filter(['users', 'sessions', 'jobs', 'password_reset_tokens'], fn ($table) => $access->isBlocked($table)));
        $this->assertFalse($access->isBlocked('proyecto_a'));
        $this->assertTrue(! in_array('proyecto_a', $access->blocked(), true));
    }
}
