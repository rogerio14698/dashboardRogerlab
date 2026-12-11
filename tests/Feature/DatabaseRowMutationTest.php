<?php

namespace Tests\Feature;

use App\Domain\Database\DatabaseAccess;
use App\Domain\Database\PrimaryKey;
use App\Domain\Database\RowMutator;
use App\Http\Controllers\DatabaseController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * IMPORTANTE: estas pruebas se ejecutan contra SQLite en memoria, no contra MariaDB. Las consultas de
 * metadatos (SHOW TABLES / DESCRIBE) se sustituyen por un controlador de prueba que lee PRAGMA y las
 * devuelve en el formato de DESCRIBE; las operaciones UPDATE/DELETE y las transacciones sí se ejecutan
 * de verdad, pero con la semántica de SQLite. No validan compatibilidad con MariaDB (p. ej. `FOR UPDATE`,
 * ni que MariaDB devuelva 0 filas al reescribir los mismos valores).
 */
class DatabaseRowMutationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, qty INTEGER)');
        DB::statement('CREATE TABLE pivot (user_id INTEGER, product_id INTEGER, qty INTEGER, PRIMARY KEY (user_id, product_id))');
        DB::statement('CREATE TABLE nokey (a INTEGER, b TEXT)');
        DB::statement('CREATE TABLE dups (id INTEGER, name TEXT)');
        DB::statement('CREATE TABLE quiet (id INTEGER PRIMARY KEY, name TEXT)');
        // Simula el UPDATE que MariaDB cuenta como 0 filas: la fila existe pero no hay cambios efectivos.
        DB::statement('CREATE TRIGGER quiet_noop BEFORE UPDATE ON quiet BEGIN SELECT RAISE(IGNORE); END');

        DB::table('items')->insert([['id' => 1, 'name' => 'a', 'qty' => 1], ['id' => 2, 'name' => 'b', 'qty' => 1], ['id' => 3, 'name' => 'c', 'qty' => 1]]);
        DB::table('pivot')->insert([['user_id' => 1, 'product_id' => 1, 'qty' => 1], ['user_id' => 1, 'product_id' => 2, 'qty' => 1], ['user_id' => 2, 'product_id' => 1, 'qty' => 1]]);
        DB::table('nokey')->insert([['a' => 1, 'b' => 'x'], ['a' => 1, 'b' => 'y']]);
        DB::table('dups')->insert([['id' => 7, 'name' => 'x'], ['id' => 7, 'name' => 'y']]);
        DB::table('quiet')->insert(['id' => 1, 'name' => 'igual']);

        $this->app->instance(DatabaseAccess::class, new class extends DatabaseAccess {
            protected function all(): array
            {
                return ['main'];
            }
        });

        $this->app->bind(DatabaseController::class, fn ($app) => new class($app->make(DatabaseAccess::class), $app->make(RowMutator::class)) extends DatabaseController {
            protected function tables(string $database): array
            {
                return ['items', 'pivot', 'nokey', 'dups', 'quiet'];
            }

            protected function columns(string $database, string $table): array
            {
                return collect(DB::select("PRAGMA table_info(`{$table}`)"))->map(fn ($c) => [
                    'name' => $c->name,
                    'type' => strtolower($c->type),
                    'nullable' => $c->notnull === 0,
                    'key' => ($c->pk > 0 || ($table === 'dups' && $c->name === 'id')) ? 'PRI' : '',
                    'default' => $c->dflt_value,
                    'extra' => '',
                ])->all();
            }
        });

        $this->actingAs(User::factory()->admin()->create());
    }

    private function payload(string $table, array $extra = []): array
    {
        return ['database' => 'main', 'table' => $table, 'values' => ['name' => 'nuevo'], ...$extra];
    }

    private function rows(string $table): int
    {
        return DB::table($table)->count();
    }

    // --- Detección (unidad, sin base de datos) ---

    public function test_primary_key_detection_requires_exactly_one_pri_column(): void
    {
        $col = fn (string $name, string $key) => ['name' => $name, 'key' => $key];

        $this->assertSame('id', PrimaryKey::single([$col('id', 'PRI'), $col('name', '')]));
        $this->assertNull(PrimaryKey::single([$col('a', ''), $col('b', 'UNI')]));
        $this->assertNull(PrimaryKey::single([]));
        $this->assertNull(PrimaryKey::single([$col('user_id', 'PRI'), $col('product_id', 'PRI')]));
        $this->assertNull(PrimaryKey::single([$col('a', 'PRI'), $col('b', ''), $col('c', 'PRI'), $col('d', 'PRI')]));
    }

    // --- Clave simple ---

    public function test_a_table_with_a_single_primary_key_can_be_edited_and_deleted(): void
    {
        $this->patch('/data-base/row', $this->payload('items', ['primary_value' => '2']))->assertRedirect();
        $this->assertSame('nuevo', DB::table('items')->where('id', 2)->value('name'));

        $this->delete('/data-base/row', $this->payload('items', ['primary_value' => '2']))->assertRedirect();
        $this->assertSame(2, $this->rows('items'));
        $this->assertNull(DB::table('items')->where('id', 2)->first());
    }

    public function test_a_single_key_operation_never_touches_more_than_one_row(): void
    {
        $this->patch('/data-base/row', $this->payload('items', ['primary_value' => '1']));
        $this->assertSame(['nuevo', 'b', 'c'], DB::table('items')->orderBy('id')->pluck('name')->all());

        $this->delete('/data-base/row', $this->payload('items', ['primary_value' => '3']));
        $this->assertSame([1, 2], DB::table('items')->orderBy('id')->pluck('id')->all());
    }

    // --- Clave compuesta o ausente ---

    public function test_composite_key_tables_reject_update_and_delete_with_422(): void
    {
        $this->patch('/data-base/row', $this->payload('pivot', ['primary_value' => '1', 'values' => ['qty' => '99']]))
            ->assertStatus(422);
        $this->delete('/data-base/row', $this->payload('pivot', ['primary_value' => '1']))->assertStatus(422);

        $this->assertSame(3, $this->rows('pivot'));
        $this->assertSame(0, DB::table('pivot')->where('qty', 99)->count());
    }

    public function test_tables_without_a_primary_key_reject_update_and_delete_with_422(): void
    {
        $this->patch('/data-base/row', $this->payload('nokey', ['primary_value' => '1', 'values' => ['b' => 'z']]))->assertStatus(422);
        $this->delete('/data-base/row', $this->payload('nokey', ['primary_value' => '1']))->assertStatus(422);

        $this->assertSame(2, $this->rows('nokey'));
        $this->assertSame(0, DB::table('nokey')->where('b', 'z')->count());
    }

    public function test_the_422_message_explains_the_requirement(): void
    {
        $this->delete('/data-base/row', $this->payload('pivot', ['primary_value' => '1']))
            ->assertStatus(422)
            ->assertSee('clave primaria de una sola columna');
    }

    // --- Garantías de una sola fila ---

    public function test_a_nonexistent_row_returns_404_and_changes_nothing(): void
    {
        $before = DB::table('items')->orderBy('id')->get()->all();

        $this->patch('/data-base/row', $this->payload('items', ['primary_value' => '999']))->assertNotFound();
        $this->delete('/data-base/row', $this->payload('items', ['primary_value' => '999']))->assertNotFound();

        $this->assertEquals($before, DB::table('items')->orderBy('id')->get()->all());
    }

    public function test_an_update_that_changes_nothing_is_valid_when_the_row_exists(): void
    {
        // El trigger hace que UPDATE afecte a 0 filas aunque la fila exista (como MariaDB sin cambios).
        $this->patch('/data-base/row', $this->payload('quiet', ['primary_value' => '1']))
            ->assertRedirect()
            ->assertSessionHas('success', 'El registro ya tenía esos valores; no se ha modificado nada.');
        $this->assertSame('igual', DB::table('quiet')->where('id', 1)->value('name'));
    }

    public function test_rewriting_the_same_values_on_a_real_row_is_not_an_error(): void
    {
        $this->patch('/data-base/row', $this->payload('items', ['primary_value' => '1', 'values' => ['name' => 'a']]))
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_a_duplicated_key_value_aborts_and_rolls_back_instead_of_affecting_two_rows(): void
    {
        $before = DB::table('dups')->orderBy('name')->get()->all();

        $this->patch('/data-base/row', $this->payload('dups', ['primary_value' => '7']))->assertStatus(409);
        $this->delete('/data-base/row', $this->payload('dups', ['primary_value' => '7']))->assertStatus(409);

        $this->assertEquals($before, DB::table('dups')->orderBy('name')->get()->all());
    }

    // --- Interfaz ---

    public function test_read_only_tables_are_shown_without_actions_and_with_a_notice(): void
    {
        foreach (['pivot', 'nokey'] as $table) {
            $this->get('/data-base?database=main&table='.$table)
                ->assertOk()
                ->assertSee('Tabla de solo lectura')
                ->assertSee('inserciones, ediciones ni eliminaciones')
                ->assertDontSee('name="primary_value"', false)
                ->assertDontSee('>Editar<', false)
                ->assertDontSee('>Eliminar<', false)
                ->assertDontSee('Nuevo registro')
                ->assertDontSee('id="new-record"', false)
                ->assertDontSee(route('database.store'), false);
        }
    }

    public function test_insert_is_rejected_with_422_on_composite_and_keyless_tables_without_running_it(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->post('/data-base/row', ['database' => 'main', 'table' => 'pivot', 'values' => ['user_id' => '9', 'product_id' => '9', 'qty' => '1']])
            ->assertStatus(422)->assertSee('clave primaria de una sola columna');
        $this->post('/data-base/row', ['database' => 'main', 'table' => 'nokey', 'values' => ['a' => '9', 'b' => 'z']])
            ->assertStatus(422);

        $this->assertSame(3, $this->rows('pivot'));
        $this->assertSame(2, $this->rows('nokey'));
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => stripos($sql, 'insert into `main`') !== false)));
    }

    public function test_insert_still_works_on_a_table_with_a_single_primary_key(): void
    {
        $this->post('/data-base/row', ['database' => 'main', 'table' => 'items', 'values' => ['name' => 'nuevo', 'qty' => '5']])
            ->assertRedirect();

        $this->assertSame(4, $this->rows('items'));
    }

    public function test_tables_with_a_single_key_show_the_new_record_form_and_button(): void
    {
        $this->get('/data-base?database=main&table=items')
            ->assertOk()
            ->assertSee('Nuevo registro')
            ->assertSee('id="new-record"', false);
    }

    public function test_tables_with_a_single_key_show_edit_and_delete_actions(): void
    {
        $this->get('/data-base?database=main&table=items')
            ->assertOk()
            ->assertDontSee('Tabla de solo lectura')
            ->assertSee('name="primary_value"', false)
            ->assertSee('>Eliminar<', false);
    }
}
