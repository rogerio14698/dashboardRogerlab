<?php

namespace Tests\Unit;

use App\Domain\Database\CellPresenter;
use App\Domain\Database\ColumnType;
use App\Domain\Database\LikePattern;
use PHPUnit\Framework\TestCase;

class DatabaseDisplayHelpersTest extends TestCase
{
    private function column(string $type, string $key = ''): array
    {
        return ['name' => 'c', 'type' => $type, 'key' => $key];
    }

    public function test_like_patterns_escape_wildcards_and_the_escape_character(): void
    {
        $this->assertSame('%abc%', LikePattern::contains('abc'));
        $this->assertSame('%100!% done%', LikePattern::contains('100% done'));
        $this->assertSame('%a!_b%', LikePattern::contains('a_b'));
        $this->assertSame('%wow!!%', LikePattern::contains('wow!'));
        $this->assertSame('%!!!%!_%', LikePattern::contains('!%_'));
        $this->assertSame("%o'brien%", LikePattern::contains("o'brien"));
    }

    public function test_column_types_are_classified(): void
    {
        foreach (['blob', 'longblob', 'varbinary(16)', 'binary(4)', 'point'] as $type) {
            $this->assertTrue(ColumnType::isBinary($this->column($type)), $type);
            $this->assertFalse(ColumnType::isSearchable($this->column($type)), $type);
        }
        foreach (['varchar(10)', 'char(2)', 'text', 'longtext', "enum('a','b')", "set('a')"] as $type) {
            $this->assertTrue(ColumnType::isSearchable($this->column($type)), $type);
        }
        foreach (['int(11)', 'decimal(5,2)', 'datetime', 'json', 'bit(1)'] as $type) {
            $this->assertFalse(ColumnType::isSearchable($this->column($type)), $type);
        }
        $this->assertTrue(ColumnType::needsPreview($this->column('text')));
        $this->assertTrue(ColumnType::needsPreview($this->column('varchar(255)')));
        $this->assertFalse(ColumnType::needsPreview($this->column('varchar(100)')));
        $this->assertFalse(ColumnType::isOrderable($this->column('longtext')));
        $this->assertFalse(ColumnType::isOrderable($this->column('blob')));
        $this->assertTrue(ColumnType::isOrderable($this->column('varchar(10)')));
    }

    public function test_cells_distinguish_null_empty_text_and_binary(): void
    {
        $this->assertSame('null', CellPresenter::present($this->column('text'), null)['kind']);
        $this->assertSame('empty', CellPresenter::present($this->column('text'), '')['kind']);
        $this->assertSame('text', CellPresenter::present($this->column('varchar(5)'), '0')['kind']);
        $this->assertSame(['kind' => 'binary', 'text' => '12 bytes', 'truncated' => false, 'locked' => true], CellPresenter::present($this->column('blob'), 12));
        $this->assertTrue(CellPresenter::present($this->column('blob'), null)['locked']);
        $this->assertFalse(CellPresenter::present($this->column('text'), null)['locked']);
    }

    public function test_long_text_is_cut_and_locked_without_touching_short_text(): void
    {
        $long = CellPresenter::present($this->column('text'), str_repeat('ñ', 250));
        $this->assertSame(200, mb_strlen($long['text']));
        $this->assertTrue($long['truncated']);
        $this->assertTrue($long['locked']);

        $exact = CellPresenter::present($this->column('text'), str_repeat('a', 200));
        $this->assertFalse($exact['truncated']);
        $this->assertFalse($exact['locked']);
    }

    public function test_invalid_utf8_is_never_rendered(): void
    {
        $cell = CellPresenter::present($this->column('text'), "\xC3\x28 raw");

        $this->assertSame('binary', $cell['kind']);
        $this->assertStringNotContainsString('raw', $cell['text']);
        $this->assertTrue($cell['locked']);
    }
}
