<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Concerns\FakesDatabaseExplorer;
use Tests\TestCase;

/**
 * D5: presentación segura y eliminación. SQLite en memoria con metadatos simulados (no MariaDB).
 */
class DatabasePresentationTest extends TestCase
{
    use FakesDatabaseExplorer;
    use RefreshDatabase;

    private const LONG_COLUMN = 'a_really_long_column_name_that_would_make_headers_ambiguous_and_wide_for_sure';

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('CREATE TABLE notes (id INTEGER PRIMARY KEY, title, body, data BLOB)');
        DB::statement('CREATE TABLE docs (id INTEGER PRIMARY KEY, payload)');
        DB::statement('CREATE TABLE slugs (slug TEXT PRIMARY KEY, note)');
        DB::statement('CREATE TABLE pivot (a INTEGER, b INTEGER, PRIMARY KEY (a, b))');
        DB::statement('CREATE TABLE nokey (name)');
        DB::statement('CREATE TABLE wide (id INTEGER PRIMARY KEY, `'.self::LONG_COLUMN.'`, `<b>x</b>`)');

        DB::table('notes')->insert([
            ['id' => 1, 'title' => 'Texto normal', 'body' => 'corto', 'data' => 'SECRETBLOB'],
            ['id' => 2, 'title' => 'Largo', 'body' => str_repeat('x', 300).'TAILMARKER', 'data' => null],
            ['id' => 3, 'title' => 'Vacio', 'body' => '', 'data' => 'x'],
            ['id' => 4, 'title' => 'Nulo', 'body' => null, 'data' => 'x'],
            ['id' => 5, 'title' => '<script>alert(1)</script>', 'body' => '<img src=x onerror=alert(1)>', 'data' => 'x'],
            ['id' => 6, 'title' => 'Comillas \' " & <b>', 'body' => "\u{65e5}\u{672c}\u{8a9e} <a href=\"x\">link</a>", 'data' => 'x'],
        ]);
        DB::table('docs')->insert([
            ['id' => 1, 'payload' => '{"a":1,"b":[1,2]}'],
            ['id' => 2, 'payload' => '{"k":"'.str_repeat('v', 400).'TAILJSON"}'],
        ]);
        DB::table('slugs')->insert([['slug' => 'x" onmouseover="alert(1)', 'note' => 'n'], ['slug' => 'ok', 'note' => 'm']]);
        DB::table('pivot')->insert([['a' => 1, 'b' => 1], ['a' => 1, 'b' => 2]]);
        DB::table('nokey')->insert([['name' => 'uno'], ['name' => 'dos']]);
        DB::table('wide')->insert(['id' => 1, self::LONG_COLUMN => 'v', '<b>x</b>' => 'w']);

        $this->fakeExplorer([
            'notes' => [
                $this->col('id', 'int(11)', 'PRI', extra: 'auto_increment'),
                $this->col('title', 'varchar(100)'),
                $this->col('body', 'text', nullable: true),
                $this->col('data', 'blob', nullable: true),
            ],
            'docs' => [$this->col('id', 'int(11)', 'PRI'), $this->col('payload', 'json', nullable: true)],
            'slugs' => [$this->col('slug', 'varchar(50)', 'PRI'), $this->col('note', 'varchar(20)')],
            'pivot' => [$this->col('a', 'int(11)', 'PRI'), $this->col('b', 'int(11)', 'PRI')],
            'nokey' => [$this->col('name', 'varchar(20)')],
            'wide' => [$this->col('id', 'int(11)', 'PRI'), $this->col(self::LONG_COLUMN, 'varchar(10)'), $this->col('<b>x</b>', 'varchar(10)')],
            'ghost' => [$this->col('id', 'int(11)', 'PRI'), $this->col('name', 'varchar(10)')],
        ]);

        $this->actingAs(User::factory()->admin()->create());
    }

    private function browse(string $table, array $query = [])
    {
        return $this->get('/data-base?'.http_build_query(['database' => 'main', 'table' => $table, ...$query]));
    }

    private function remove(array $payload)
    {
        return $this->delete('/data-base/row', ['database' => 'main', ...$payload]);
    }

    // --- Presentación ---

    public function test_short_text_is_shown_normally(): void
    {
        $this->browse('notes')->assertOk()->assertSee('Texto normal')->assertSee('corto');
    }

    public function test_long_text_is_cut_in_the_query_and_in_the_page(): void
    {
        $this->listenToQueries();

        $this->browse('notes')->assertOk()->assertDontSee('TAILMARKER')->assertSee('(recortado)');

        $this->assertStringContainsString('substr(`body`, 1, 201) as `body`', implode(' ', $this->queriesContaining('from `main`.`notes`')));
    }

    public function test_json_is_previewed_and_long_json_is_limited(): void
    {
        $this->browse('docs')->assertOk()
            ->assertSee(e('{"a":1,"b":[1,2]}'), false)
            ->assertDontSee('TAILJSON')
            ->assertSee('(recortado)');
    }

    public function test_null_and_empty_string_are_shown_differently(): void
    {
        $html = $this->browse('notes')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<em class="textoSuave">(cadena vacía)</em>'));
        $this->assertGreaterThanOrEqual(1, substr_count($html, '<em class="textoSuave">NULL</em>'));
    }

    public function test_binary_values_are_never_loaded_or_shown(): void
    {
        $this->listenToQueries();

        $this->browse('notes')->assertOk()
            ->assertDontSee('SECRETBLOB')
            ->assertSee('binario · 10 bytes');

        $sql = implode(' ', $this->queriesContaining('from `main`.`notes`'));
        $this->assertStringContainsString('length(`data`)', $sql);
        $this->assertStringNotContainsString('select `id`, `title`, substr(`body`, 1, 201) as `body`, `data` from', $sql);
    }

    public function test_long_and_hostile_column_names_are_escaped_and_not_altered(): void
    {
        $response = $this->browse('wide')->assertOk();

        $response->assertSee(self::LONG_COLUMN);
        $response->assertSee('&lt;b&gt;x&lt;/b&gt;', false);
        $response->assertDontSee('<th><b>x</b>', false);
        $this->assertSame('<b>x</b>', $response->viewData('columns')[2]['name']);
    }

    public function test_html_and_javascript_values_are_rendered_as_text(): void
    {
        $response = $this->browse('notes')->assertOk();

        $response->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $response->assertDontSee('<script>alert(1)</script>', false);
        $response->assertSee('&lt;img src=x onerror=alert(1)&gt;', false);
        $response->assertDontSee('<img src=x', false);
        $response->assertSee('&lt;a href=&quot;x&quot;&gt;link&lt;/a&gt;', false);
        $response->assertDontSee('<a href="x">link</a>', false);
        $response->assertSee('Comillas &#039; &quot; &amp; &lt;b&gt;', false);
        $response->assertSee("\u{65e5}\u{672c}\u{8a9e}");
    }

    public function test_values_are_never_duplicated_in_title_attributes(): void
    {
        $this->browse('notes')->assertOk()->assertDontSee(' title="', false);
    }

    public function test_attributes_built_from_record_values_are_escaped(): void
    {
        $response = $this->browse('slugs')->assertOk();

        $response->assertDontSee('data-value="x" onmouseover', false);
        $response->assertSee('data-value="x&quot; onmouseover=&quot;alert(1)"', false);
        $response->assertSee('data-database="main"', false);
        $response->assertSee('data-table="slugs"', false);
        $response->assertSee('data-key="slug"', false);
    }

    public function test_truncated_and_binary_columns_are_left_out_of_the_edit_form_so_they_cannot_be_overwritten(): void
    {
        $html = $this->browse('notes')->assertOk()->getContent();

        preg_match('/<form id="edit-'.md5('2').'".*?<\/form>/s', $html, $long);
        $this->assertStringNotContainsString('name="values[body]"', $long[0]);
        $this->assertStringNotContainsString('name="values[data]"', $long[0]);
        $this->assertStringContainsString('name="values[title]"', $long[0]);
        $this->assertStringContainsString('body, data', $long[0]);

        preg_match('/<form id="edit-'.md5('3').'".*?<\/form>/s', $html, $short);
        $this->assertStringContainsString('name="values[body]"', $short[0]);
        $this->assertStringNotContainsString('name="values[data]"', $short[0]);
    }

    public function test_saving_an_edit_without_the_locked_columns_keeps_their_full_value(): void
    {
        $this->patch('/data-base/row', ['database' => 'main', 'table' => 'notes', 'primary_value' => '2', 'values' => ['title' => 'Nuevo titulo']])
            ->assertRedirect();

        $row = DB::table('notes')->where('id', 2)->first();
        $this->assertSame('Nuevo titulo', $row->title);
        $this->assertSame(300 + strlen('TAILMARKER'), strlen($row->body));
    }

    // --- Errores y estados ---

    public function test_a_database_error_shows_a_generic_message_and_is_reported(): void
    {
        Exceptions::fake();

        $response = $this->browse('ghost')->assertOk();

        $response->assertSee('No se han podido cargar los registros');
        $html = $response->getContent();
        $this->assertStringNotContainsStringIgnoringCase('no such table', $html);
        $this->assertStringNotContainsStringIgnoringCase('from `main`', $html);
        $this->assertStringNotContainsStringIgnoringCase('sqlite', $html);
        Exceptions::assertReported(QueryException::class);
    }

    public function test_the_empty_and_no_result_states_do_not_look_like_errors(): void
    {
        DB::table('docs')->delete();

        $this->browse('docs')->assertOk()->assertSee('La tabla está vacía.')->assertDontSee('No se han podido cargar');
    }

    // --- Eliminación ---

    public function test_deleting_requires_authentication_and_permission(): void
    {
        auth()->logout();
        $this->delete('/data-base/row', ['database' => 'main', 'table' => 'notes', 'primary_value' => '1'])->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create());
        $this->remove(['table' => 'notes', 'primary_value' => '1'])->assertForbidden();

        $this->assertSame(6, DB::table('notes')->count());
    }

    public function test_deleting_validates_everything_again_on_the_server(): void
    {
        $cases = [
            'no key' => [['table' => 'notes'], 302],
            'manipulated key' => [['table' => 'notes', 'primary_value' => '1abc'], 422],
            'missing row' => [['table' => 'notes', 'primary_value' => '999'], 404],
            'unknown table' => [['table' => 'nope', 'primary_value' => '1'], 404],
            'composite key' => [['table' => 'pivot', 'primary_value' => '1'], 422],
            'no primary key' => [['table' => 'nokey', 'primary_value' => 'uno'], 422],
        ];

        foreach ($cases as $label => [$payload, $status]) {
            $this->remove($payload)->assertStatus($status);
        }

        $this->assertSame(6, DB::table('notes')->count());
        $this->assertSame(2, DB::table('pivot')->count());
        $this->assertSame(2, DB::table('nokey')->count());
    }

    public function test_deleting_from_a_blocked_database_is_refused(): void
    {
        $this->delete('/data-base/row', ['database' => 'information_schema', 'table' => 'tables', 'primary_value' => '1'])->assertNotFound();
        $this->delete('/data-base/row', ['database' => DB::connection()->getDatabaseName(), 'table' => 'users', 'primary_value' => '1'])->assertNotFound();
    }

    public function test_a_successful_delete_removes_only_that_row_and_the_page_is_not_stale(): void
    {
        $this->remove(['table' => 'notes', 'primary_value' => '1'])
            ->assertRedirect(route('database.index', ['database' => 'main', 'table' => 'notes']))
            ->assertSessionHas('success', 'Registro eliminado correctamente.');

        $this->assertNull(DB::table('notes')->where('id', 1)->first());
        $this->assertSame(5, DB::table('notes')->count());

        $this->get(route('database.index', ['database' => 'main', 'table' => 'notes']))
            ->assertOk()
            ->assertSee('Registro eliminado correctamente.')
            ->assertDontSee('Texto normal');
    }

    public function test_a_failing_delete_reports_a_generic_error_and_keeps_the_row(): void
    {
        Exceptions::fake();
        DB::statement("CREATE TRIGGER no_delete BEFORE DELETE ON notes BEGIN SELECT RAISE(ABORT, 'secret internal detail'); END");

        $response = $this->remove(['table' => 'notes', 'primary_value' => '1'])->assertStatus(500);

        $this->assertStringContainsString('No se ha podido completar la operación', $response->exception->getMessage());
        $this->assertStringNotContainsString('secret internal detail', $response->exception->getMessage());
        $this->assertSame(6, DB::table('notes')->count());
        Exceptions::assertReported(QueryException::class);
    }

    public function test_delete_actions_are_not_offered_without_a_simple_key(): void
    {
        foreach (['pivot', 'nokey'] as $table) {
            $this->browse($table)->assertOk()->assertDontSee('data-confirm-delete', false)->assertSee('Solo lectura');
        }
        $this->browse('notes')->assertOk()->assertSee('data-confirm-delete', false);
    }
}
