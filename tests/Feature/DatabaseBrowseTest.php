<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesDatabaseExplorer;
use Tests\TestCase;

/**
 * D4: búsqueda y paginación. SQLite en memoria con metadatos simulados: validan la lógica de la aplicación
 * (qué columnas se buscan, escape de LIKE, límites, orden, ausencia de COUNT), no el comportamiento de MariaDB.
 */
class DatabaseBrowseTest extends TestCase
{
    use FakesDatabaseExplorer;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('CREATE TABLE notes (id INTEGER PRIMARY KEY, title, body, amount, data BLOB)');
        DB::statement('CREATE TABLE plain (id INTEGER PRIMARY KEY, qty)');
        DB::statement('CREATE TABLE emptyt (id INTEGER PRIMARY KEY, title)');
        DB::statement('CREATE TABLE many (id INTEGER PRIMARY KEY, title)');
        DB::statement('CREATE TABLE pivot (a INTEGER, b INTEGER, label, PRIMARY KEY (a, b))');
        DB::statement('CREATE TABLE nokey (name, n)');

        DB::table('notes')->insert([
            ['id' => 1, 'title' => 'Alpha report', 'body' => '100% done', 'amount' => 5, 'data' => 'SECRETBLOB'],
            ['id' => 2, 'title' => 'beta_test', 'body' => 'under_score', 'amount' => 6, 'data' => 'x'],
            ['id' => 3, 'title' => 'Gamma', 'body' => 'wow! really', 'amount' => 7, 'data' => 'x'],
            ['id' => 4, 'title' => "\u{d1}and\u{fa}", 'body' => 'plain', 'amount' => 8, 'data' => 'x'],
            ['id' => 5, 'title' => "O'Reilly", 'body' => 'say "hi"', 'amount' => 9, 'data' => 'x'],
            ['id' => 6, 'title' => 'Delta', 'body' => 'plain', 'amount' => 10, 'data' => 'x'],
        ]);
        DB::table('plain')->insert([['id' => 1, 'qty' => 5]]);

        mt_srand(7);
        $ids = range(1, 60);
        shuffle($ids);
        foreach ($ids as $id) {
            DB::table('many')->insert(['id' => $id, 'title' => sprintf('item %02d', $id)]);
        }
        $pairs = [[2, 2], [1, 3], [2, 1], [1, 1], [3, 1], [1, 2]];
        foreach ($pairs as [$a, $b]) {
            DB::table('pivot')->insert(['a' => $a, 'b' => $b, 'label' => "l{$a}{$b}"]);
        }
        DB::table('nokey')->insert([['name' => 'zeta', 'n' => 1], ['name' => 'alfa', 'n' => 2], ['name' => 'alfa', 'n' => 1]]);

        $this->fakeExplorer([
            'notes' => [
                $this->col('id', 'int(11)', 'PRI', extra: 'auto_increment'),
                $this->col('title', 'varchar(100)'),
                $this->col('body', 'text', nullable: true),
                $this->col('amount', 'int(11)', nullable: true),
                $this->col('data', 'blob', nullable: true),
            ],
            'plain' => [$this->col('id', 'int(11)', 'PRI'), $this->col('qty', 'int(11)')],
            'emptyt' => [$this->col('id', 'int(11)', 'PRI'), $this->col('title', 'varchar(20)')],
            'many' => [$this->col('id', 'int(11)', 'PRI'), $this->col('title', 'varchar(20)')],
            'pivot' => [$this->col('a', 'int(11)', 'PRI'), $this->col('b', 'int(11)', 'PRI'), $this->col('label', 'varchar(20)')],
            'nokey' => [$this->col('name', 'varchar(20)'), $this->col('n', 'int(11)')],
        ]);

        $this->actingAs(User::factory()->admin()->create());
    }

    private function browse(array $query = [], string $table = 'notes')
    {
        return $this->get('/data-base?'.http_build_query(['database' => 'main', 'table' => $table, ...$query]));
    }

    /** @return list<int|string> */
    private function ids(\Illuminate\Testing\TestResponse $response, string $column = 'id'): array
    {
        return array_column($response->viewData('rows'), $column);
    }

    // --- Búsqueda ---

    public function test_a_normal_search_finds_matching_rows_only(): void
    {
        $this->assertSame([1], $this->ids($this->browse(['search' => 'alpha'])->assertOk()));
    }

    public function test_a_search_without_results_says_so_and_keeps_the_context(): void
    {
        $this->browse(['search' => 'zzzz'])->assertOk()
            ->assertSee('Sin resultados para la búsqueda.')
            ->assertSee('name="table" value="notes"', false)
            ->assertSee('value="zzzz"', false);
    }

    public function test_an_empty_or_blank_search_does_not_filter_or_run_a_like_query(): void
    {
        $this->listenToQueries();

        foreach (['', '   '] as $term) {
            $this->assertCount(6, $this->ids($this->browse(['search' => $term])->assertOk()));
        }
        $this->assertSame([], $this->queriesContaining(' like '));
    }

    public function test_like_wildcards_and_the_escape_character_are_searched_literally(): void
    {
        $this->assertSame([1], $this->ids($this->browse(['search' => '%'])));
        $this->assertSame([2], $this->ids($this->browse(['search' => '_'])));
        $this->assertSame([3], $this->ids($this->browse(['search' => '!'])));
        $this->assertSame([2], $this->ids($this->browse(['search' => 'a_t'])));
        $this->assertSame([1], $this->ids($this->browse(['search' => '0% d'])));
        $this->assertSame([], $this->ids($this->browse(['search' => 'a%t'])));
        $this->assertSame([], $this->ids($this->browse(['search' => '!%'])));
    }

    public function test_quotes_and_unicode_are_searched_literally(): void
    {
        $this->assertSame([5], $this->ids($this->browse(['search' => "'"])));
        $this->assertSame([5], $this->ids($this->browse(['search' => '"'])));
        $this->assertSame([4], $this->ids($this->browse(['search' => "and\u{fa}"])));
    }

    public function test_a_search_longer_than_100_characters_is_rejected_with_422(): void
    {
        $this->browse(['search' => str_repeat('a', 101)])->assertStatus(422)->assertSee('100 caracteres');
        $this->browse(['search' => str_repeat('a', 100)])->assertOk();
        $this->browse(['search' => str_repeat("\u{f1}", 100)])->assertOk();
        $this->browse(['search' => str_repeat("\u{f1}", 101)])->assertStatus(422);
    }

    public function test_a_search_that_is_not_a_string_is_rejected_with_422(): void
    {
        $this->get('/data-base?database=main&table=notes&search[]=a')->assertStatus(422);
        $this->get('/data-base?database=main&table=notes&search[a]=b')->assertStatus(422);
    }

    public function test_sql_injection_attempts_are_treated_as_plain_text(): void
    {
        $this->assertSame([], $this->ids($this->browse(['search' => "' OR '1'='1"])));
        $this->assertSame([], $this->ids($this->browse(['search' => "'; DROP TABLE notes; --"])));
        $this->assertSame([], $this->ids($this->browse(['search' => '%" OR 1=1 --'])));

        $this->assertSame(6, DB::table('notes')->count());
    }

    public function test_search_only_uses_text_columns_never_binary_or_numeric_ones(): void
    {
        $this->listenToQueries();

        $this->assertSame([], $this->ids($this->browse(['search' => 'secretblob'])));
        $this->assertSame([], $this->ids($this->browse(['search' => '9'])));

        $sql = implode(' ', $this->queriesContaining(' like '));
        $this->assertStringContainsString('`title` like ?', $sql);
        $this->assertStringContainsString('`body` like ?', $sql);
        $this->assertStringNotContainsString('`data` like', $sql);
        $this->assertStringNotContainsString('`amount` like', $sql);
        $this->assertStringNotContainsString('cast(', $sql);
    }

    public function test_a_table_without_text_columns_reports_it_and_runs_no_data_query(): void
    {
        $this->listenToQueries();

        $this->browse(['search' => '5'], 'plain')->assertOk()
            ->assertSee('no tiene columnas de texto en las que buscar');

        $this->assertSame([], $this->queriesContaining('from `main`.`plain`'));
    }

    public function test_search_values_are_always_bound_and_never_concatenated(): void
    {
        $this->listenToQueries();
        $this->browse(['search' => "x'; --"]);

        $sql = implode(' ', $this->queriesContaining('from `main`.`notes`'));
        $this->assertStringNotContainsString("x'", $sql);
        $this->assertStringContainsString("escape '!'", $sql);
    }

    public function test_the_search_term_is_kept_when_changing_page_and_table_links_reset_it(): void
    {
        $response = $this->browse(['search' => 'item'], 'many')->assertOk();

        $response->assertSee('database=main&amp;table=many&amp;search=item&amp;page=2', false);
        $response->assertSee('href="http://localhost/data-base?database=main&amp;table=many"', false);
        $response->assertSee('href="http://localhost/data-base?database=main&amp;table=pivot"', false);
        $response->assertSee('Limpiar');

        $this->assertSame(range(26, 50), $this->ids($this->browse(['search' => 'item', 'page' => 2], 'many')));
    }

    // --- Paginación ---

    public function test_an_empty_table_is_reported_and_has_no_pagination(): void
    {
        $this->browse([], 'emptyt')->assertOk()->assertSee('La tabla está vacía.')->assertDontSee('Siguiente');
    }

    public function test_fewer_than_25_rows_fit_in_one_page(): void
    {
        $this->browse()->assertOk()->assertDontSee('Siguiente')->assertDontSee('Anterior');
    }

    public function test_more_than_25_rows_are_paginated_with_25_per_page_by_default(): void
    {
        $first = $this->browse([], 'many')->assertOk()->assertSee('Siguiente');

        $this->assertSame(range(1, 25), $this->ids($first));
        $this->assertSame(range(51, 60), $this->ids($this->browse(['page' => 3], 'many')));
    }

    public function test_allowed_page_sizes_work_and_others_are_rejected_with_422(): void
    {
        $this->assertCount(50, $this->ids($this->browse(['per_page' => 50], 'many')));
        $this->assertCount(60, $this->ids($this->browse(['per_page' => 100], 'many')));

        foreach (['101', '1000', '0', '-5', '24', 'abc', '25.5'] as $bad) {
            $this->browse(['per_page' => $bad], 'many')->assertStatus(422);
        }
    }

    public function test_invalid_page_numbers_are_rejected_with_422(): void
    {
        foreach (['0', '-1', 'abc', '1.5', '10001', '99999999999999999999'] as $bad) {
            $this->browse(['page' => $bad], 'many')->assertStatus(422);
        }
        $this->browse(['page' => 10000], 'many')->assertOk();
    }

    public function test_a_page_beyond_the_data_is_handled_without_sql_errors(): void
    {
        $this->browse(['page' => 99], 'many')->assertOk()
            ->assertSee('No hay registros en esta página.')
            ->assertSee('Primera');
    }

    public function test_the_order_is_stable_and_pages_have_no_duplicates_or_gaps(): void
    {
        $all = [];
        foreach ([1, 2, 3] as $page) {
            $ids = $this->ids($this->browse(['page' => $page], 'many'));
            $this->assertSame($ids, $this->ids($this->browse(['page' => $page], 'many')));
            $all = [...$all, ...$ids];
        }

        $this->assertSame(range(1, 60), $all);
    }

    public function test_composite_keys_are_ordered_by_all_their_columns(): void
    {
        $rows = $this->browse([], 'pivot')->viewData('rows');

        $this->assertSame(['11', '12', '13', '21', '22', '31'], array_map(fn ($r) => $r['a'].$r['b'], $rows));
    }

    public function test_a_table_without_a_key_is_ordered_by_its_orderable_columns_not_an_invented_one(): void
    {
        $this->listenToQueries();
        $rows = $this->browse([], 'nokey')->viewData('rows');

        $this->assertSame(['alfa1', 'alfa2', 'zeta1'], array_map(fn ($r) => $r['name'].$r['n'], $rows));
        $this->assertStringContainsString('order by `name`, `n`', implode(' ', $this->queriesContaining('from `main`.`nokey`')));
    }

    public function test_user_input_can_never_choose_the_order(): void
    {
        $this->listenToQueries();
        $this->browse(['sort' => 'title; DROP TABLE notes', 'order' => 'desc', 'orderBy' => 'amount']);

        $sql = implode(' ', $this->queriesContaining('from `main`.`notes`'));
        $this->assertStringContainsString('order by `id` limit', $sql);
        $this->assertStringNotContainsString('drop', $sql);
    }

    public function test_pagination_uses_limit_offset_and_no_count_query(): void
    {
        $this->listenToQueries();
        $this->browse(['page' => 2], 'many');

        $this->assertSame([], $this->queriesContaining('count('));
        $data = array_values(array_filter($this->queryLog, fn ($q) => str_contains($q[0], 'from `main`.`many`')));
        $this->assertCount(1, $data);
        $this->assertStringContainsString('limit ? offset ?', $data[0][0]);
        $this->assertSame([26, 25], array_slice($data[0][1], -2));
    }

    public function test_selecting_a_table_runs_a_single_data_query(): void
    {
        $this->listenToQueries();
        $this->browse([], 'many');

        $this->assertCount(1, $this->queriesContaining('from `main`.`many`'));
    }

    public function test_search_and_page_size_are_kept_in_pagination_links(): void
    {
        $this->browse(['search' => 'item', 'per_page' => 25], 'many')
            ->assertSee('search=item&amp;per_page=25&amp;page=2', false);
    }
}
