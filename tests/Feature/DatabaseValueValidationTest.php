<?php

namespace Tests\Feature;

use App\Domain\Database\DatabaseAccess;
use App\Domain\Database\RowMutator;
use App\Http\Controllers\DatabaseController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * IMPORTANTE: se ejecutan contra SQLite en memoria, no contra MariaDB. El controlador de prueba devuelve
 * metadatos con el formato y los tipos de DESCRIBE de MariaDB (incluida una columna generada), pero la
 * tabla física de SQLite es permisiva. Validan la lógica de la aplicación (qué se acepta, qué se escribe
 * y que se rechace con 422 antes de ejecutar SQL), no el comportamiento de conversión de MariaDB.
 */
class DatabaseValueValidationTest extends TestCase
{
    use RefreshDatabase;

    private function describe(string $name, string $type, bool $nullable = false, string $key = '', mixed $default = null, string $extra = ''): array
    {
        return compact('name', 'type', 'nullable', 'key', 'default', 'extra');
    }

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("CREATE TABLE typed (id INTEGER PRIMARY KEY, qty, price, name, note, born, status DEFAULT 'a', calc, blobby, score DEFAULT 5, tag DEFAULT 'dft')");
        DB::table('typed')->insert(['id' => 1, 'qty' => 1, 'price' => '1.00', 'name' => 'orig', 'note' => 'n', 'status' => 'a', 'score' => 5]);

        $metadata = [
            $this->describe('id', 'int(10) unsigned', key: 'PRI', extra: 'auto_increment'),
            $this->describe('qty', 'tinyint(3) unsigned'),
            $this->describe('price', 'decimal(5,2)', nullable: true),
            $this->describe('name', 'varchar(5)'),
            $this->describe('note', 'varchar(10)', nullable: true),
            $this->describe('born', 'date', nullable: true),
            $this->describe('status', "enum('a','b')", default: 'a'),
            $this->describe('calc', 'int(11)', nullable: true, extra: 'VIRTUAL GENERATED'),
            $this->describe('blobby', 'blob', nullable: true),
            $this->describe('score', 'int(11)', default: '5'),
            $this->describe('tag', 'varchar(5)', default: 'dft'),
        ];

        $this->app->instance(DatabaseAccess::class, new class extends DatabaseAccess {
            protected function all(): array
            {
                return ['main'];
            }
        });
        $this->app->bind(DatabaseController::class, fn ($app) => new class($app->make(DatabaseAccess::class), $app->make(RowMutator::class), $metadata) extends DatabaseController {
            public function __construct(DatabaseAccess $access, RowMutator $mutator, private array $metadata)
            {
                parent::__construct($access, $mutator);
            }

            protected function tables(string $database): array
            {
                return ['typed'];
            }

            protected function columns(string $database, string $table): array
            {
                return $this->metadata;
            }
        });

        $this->actingAs(User::factory()->admin()->create());
    }

    private function insert(array $values, array $extra = [])
    {
        return $this->post('/data-base/row', ['database' => 'main', 'table' => 'typed', 'values' => $values, ...$extra]);
    }

    private function update(array $values, string $primary = '1', array $extra = [])
    {
        return $this->patch('/data-base/row', ['database' => 'main', 'table' => 'typed', 'primary_value' => $primary, 'values' => $values, ...$extra]);
    }

    private function valid(array $override = []): array
    {
        return ['qty' => '10', 'price' => '12.34', 'name' => 'abc', 'note' => 'hola', 'born' => '2024-02-29', 'status' => 'b', 'score' => '7', ...$override];
    }

    private function total(): int
    {
        return DB::table('typed')->count();
    }

    // --- INSERT / UPDATE válidos ---

    public function test_a_valid_insert_with_several_types_is_written(): void
    {
        $this->insert($this->valid())->assertRedirect()->assertSessionHasNoErrors();

        $row = DB::table('typed')->where('id', 2)->first();
        $this->assertSame('abc', $row->name);
        $this->assertSame('2024-02-29', $row->born);
        $this->assertSame('b', $row->status);
        $this->assertEquals(10, $row->qty);
        $this->assertEquals(7, $row->score);
    }

    public function test_a_valid_update_changes_only_the_submitted_columns(): void
    {
        $this->update(['qty' => '200', 'name' => 'nuevo'])->assertRedirect();

        $row = DB::table('typed')->where('id', 1)->first();
        $this->assertEquals(200, $row->qty);
        $this->assertSame('nuevo', $row->name);
        $this->assertSame('n', $row->note);
    }

    // --- Rechazos: ningún valor se convierte ni se escribe ---

    public function test_invalid_integers_are_rejected_with_422_and_nothing_is_written(): void
    {
        foreach (['abc', '1.5', '1abc', '256', '-1'] as $bad) {
            $this->insert($this->valid(['qty' => $bad]))->assertStatus(422)->assertSee('«qty»');
            $this->update(['qty' => $bad])->assertStatus(422);
        }

        $this->assertSame(1, $this->total());
        $this->assertEquals(1, DB::table('typed')->where('id', 1)->value('qty'));
    }

    public function test_decimal_precision_and_scale_are_enforced(): void
    {
        $this->insert($this->valid(['price' => '1.234']))->assertStatus(422)->assertSee('«price»');
        $this->insert($this->valid(['price' => '1234.5']))->assertStatus(422);
        $this->insert($this->valid(['price' => '123.45']))->assertRedirect();

        $this->assertSame(2, $this->total());
    }

    public function test_an_empty_numeric_field_is_never_turned_into_zero(): void
    {
        // qty es NOT NULL sin valor por defecto: vacío no es válido.
        $this->insert($this->valid(['qty' => '']))->assertStatus(422)->assertSee('no puede estar vacía');
        $this->assertSame(1, $this->total());

        // price admite NULL: vacío es NULL, no 0.
        $this->insert($this->valid(['price' => '']))->assertRedirect();
        $this->assertNull(DB::table('typed')->where('id', 2)->value('price'));
    }

    public function test_an_empty_field_uses_the_column_default_on_insert(): void
    {
        $values = $this->valid(['score' => '', 'status' => '']);

        $this->insert($values)->assertRedirect();

        $row = DB::table('typed')->where('id', 2)->first();
        $this->assertEquals(5, $row->score);
        $this->assertSame('a', $row->status);
    }

    public function test_an_omitted_text_column_uses_its_default_but_an_explicit_empty_string_is_stored_as_empty(): void
    {
        // Columna omitida: se aplica el valor por defecto.
        $this->insert($this->valid())->assertRedirect();
        $this->assertSame('dft', DB::table('typed')->where('id', 2)->value('tag'));

        // Campo enviado vacío: se guarda '' aunque la columna tenga valor por defecto.
        $this->insert($this->valid(['tag' => '']))->assertRedirect();
        $this->assertSame('', DB::table('typed')->where('id', 3)->value('tag'));

        $this->update(['qty' => '3', 'tag' => ''])->assertRedirect();
        $this->assertSame('', DB::table('typed')->where('id', 1)->value('tag') ?? 'NULL');
    }

    public function test_an_update_that_omits_a_text_column_leaves_it_untouched(): void
    {
        DB::table('typed')->where('id', 1)->update(['tag' => 'keep']);

        $this->update(['qty' => '3'])->assertRedirect();

        $this->assertSame('keep', DB::table('typed')->where('id', 1)->value('tag'));
    }

    public function test_an_empty_not_null_numeric_field_cannot_be_blanked_on_update(): void
    {
        $this->update(['score' => ''])->assertStatus(422);

        $this->assertEquals(5, DB::table('typed')->where('id', 1)->value('score'));
    }

    public function test_empty_text_is_an_empty_string_and_null_must_be_explicit_and_allowed(): void
    {
        $this->insert($this->valid(['note' => '']))->assertRedirect();
        $this->assertSame('', DB::table('typed')->where('id', 2)->value('note'));

        $this->update(['qty' => '3'], '1', ['nulls' => ['note']])->assertRedirect();
        $this->assertNull(DB::table('typed')->where('id', 1)->value('note'));

        $this->update(['qty' => '3'], '1', ['nulls' => ['name']])->assertStatus(422)->assertSee('no admite NULL');
        $this->assertSame('orig', DB::table('typed')->where('id', 1)->value('name'));
    }

    public function test_invalid_dates_are_rejected(): void
    {
        foreach (['2023-02-30', '2023-13-01', '31/12/2023', 'ayer'] as $bad) {
            $this->insert($this->valid(['born' => $bad]))->assertStatus(422)->assertSee('«born»');
        }
        $this->assertSame(1, $this->total());

        $this->insert($this->valid(['born' => '']))->assertRedirect();
        $this->assertNull(DB::table('typed')->where('id', 2)->value('born'));
    }

    public function test_enum_values_must_be_in_the_allowed_list(): void
    {
        $this->insert($this->valid(['status' => 'c']))->assertStatus(422)->assertSee('«status»');
        $this->update(['status' => 'A'])->assertStatus(422);
        $this->update(['status' => 'b'])->assertRedirect();
        $this->assertSame('b', DB::table('typed')->where('id', 1)->value('status'));
    }

    public function test_text_longer_than_the_column_is_rejected(): void
    {
        $this->insert($this->valid(['name' => 'abcdef']))->assertStatus(422)->assertSee('«name»');
        $this->update(['name' => 'abcdef'])->assertStatus(422);

        $this->assertSame('orig', DB::table('typed')->where('id', 1)->value('name'));
    }

    public function test_all_errors_are_reported_together_without_leaking_sql(): void
    {
        $response = $this->insert($this->valid(['qty' => 'x', 'born' => 'y']));

        $response->assertStatus(422)->assertSee('«qty»')->assertSee('«born»');
        $this->assertDoesNotMatchRegularExpression('/insert into|sqlstate|select /i', $response->exception->getMessage());
    }

    // --- Columnas generadas y binarias ---

    public function test_generated_columns_are_never_written(): void
    {
        $this->insert($this->valid(['calc' => '99']))->assertRedirect();
        $this->update(['qty' => '4', 'calc' => '99'])->assertRedirect();

        $this->assertNull(DB::table('typed')->where('id', 2)->value('calc'));
        $this->assertNull(DB::table('typed')->where('id', 1)->value('calc'));
    }

    public function test_nulls_must_be_a_list_of_existing_editable_nullable_columns(): void
    {
        $before = DB::table('typed')->where('id', 1)->first();

        $cases = [
            'nonexistent' => [['nulls' => ['nope']], 'no existe'],
            'duplicated' => [['nulls' => ['note', 'note']], 'repetidas'],
            'not nullable' => [['nulls' => ['qty']], 'no admite NULL'],
            'generated' => [['nulls' => ['calc']], 'no se puede modificar'],
            'auto_increment primary key' => [['nulls' => ['id']], 'no se puede modificar'],
            'value and null together' => [['nulls' => ['note']], 'a la vez', ['note' => 'algo']],
        ];

        foreach ($cases as $case) {
            $extra = $case[0];
            $message = $case[1];
            $values = $case[2] ?? ['qty' => '3'];
            $this->update($values, '1', $extra)->assertStatus(422)->assertSee($message);
            $this->insert($this->valid($values), $extra)->assertStatus(422);
        }

        $this->patch('/data-base/row', ['database' => 'main', 'table' => 'typed', 'primary_value' => '1', 'values' => ['qty' => '3'], 'nulls' => ['a' => 'note']])
            ->assertStatus(422);

        $this->assertEquals($before, DB::table('typed')->where('id', 1)->first());
        $this->assertSame(1, $this->total());
    }

    public function test_an_explicit_null_still_works_on_nullable_columns(): void
    {
        $this->update(['qty' => '3'], '1', ['nulls' => ['note', 'born']])->assertRedirect();
        $this->assertNull(DB::table('typed')->where('id', 1)->value('note'));

        $this->insert($this->valid(['note' => '']), ['nulls' => ['note']])->assertRedirect();
        $this->assertNull(DB::table('typed')->where('id', 2)->value('note'));
    }

    public function test_binary_columns_are_not_editable_but_an_empty_field_is_ignored(): void
    {
        $this->insert($this->valid(['blobby' => 'datos']))->assertStatus(422)->assertSee('«blobby»');
        $this->insert($this->valid(['blobby' => '']))->assertRedirect();

        $this->assertNull(DB::table('typed')->where('id', 2)->value('blobby'));
    }

    // --- Clave primaria ---

    public function test_a_primary_value_incompatible_with_the_key_type_is_rejected(): void
    {
        foreach (['1abc', 'abc', '1.0', '-1', '4294967296'] as $bad) {
            $this->update(['qty' => '9'], $bad)->assertStatus(422)->assertSee('Clave primaria no válida');
            $this->delete('/data-base/row', ['database' => 'main', 'table' => 'typed', 'primary_value' => $bad])->assertStatus(422);
        }

        $this->assertSame(1, $this->total());
        $this->assertEquals(1, DB::table('typed')->where('id', 1)->value('qty'));
    }

    public function test_a_valid_primary_value_still_updates_and_deletes_one_row(): void
    {
        DB::table('typed')->insert(['id' => 2, 'qty' => 1, 'name' => 'dos']);

        $this->update(['qty' => '9'], '001')->assertRedirect();
        $this->assertEquals(9, DB::table('typed')->where('id', 1)->value('qty'));
        $this->assertEquals(1, DB::table('typed')->where('id', 2)->value('qty'));

        $this->delete('/data-base/row', ['database' => 'main', 'table' => 'typed', 'primary_value' => '2'])->assertRedirect();
        $this->assertSame(1, $this->total());
    }
}
