<?php

namespace Tests\Unit;

use App\Domain\Database\ColumnValue;
use App\Domain\Database\InvalidColumnValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Reglas por tipo, con los tipos tal y como los devuelve DESCRIBE de MariaDB. No usa base de datos. */
class ColumnValueTest extends TestCase
{
    private function column(string $type, bool $nullable = false, mixed $default = null, string $extra = ''): array
    {
        return ['name' => 'c', 'type' => $type, 'nullable' => $nullable, 'key' => '', 'default' => $default, 'extra' => $extra];
    }

    /** @return array<string, array{string, string}> */
    public static function valid(): array
    {
        return [
            'tinyint max' => ['tinyint(4)', '127'],
            'tinyint min' => ['tinyint(4)', '-128'],
            'tinyint unsigned max' => ['tinyint(3) unsigned', '255'],
            'smallint' => ['smallint(6)', '-32768'],
            'int' => ['int(11)', '2147483647'],
            'bigint max' => ['bigint(20)', '9223372036854775807'],
            'bigint unsigned max' => ['bigint(20) unsigned', '18446744073709551615'],
            'tinyint(1) as boolean 1' => ['tinyint(1)', '1'],
            'decimal' => ['decimal(5,2)', '123.45'],
            'decimal negative' => ['decimal(5,2)', '-1.5'],
            'decimal int only' => ['decimal(5,2)', '999'],
            'decimal(10,0) default' => ['decimal(10,0)', '1234567890'],
            'float' => ['float', '-1.5e3'],
            'double unsigned' => ['double unsigned', '0.5'],
            'bit(3)' => ['bit(3)', '101'],
            'varchar exact' => ['varchar(3)', 'abc'],
            'varchar multibyte counts characters' => ['varchar(3)', 'ñañ'],
            'text' => ['text', 'hola'],
            'char' => ['char(2)', 'ab'],
            'date' => ['date', '2024-02-29'],
            'datetime' => ['datetime', '2024-12-31 23:59:59'],
            'datetime-local input' => ['datetime', '2024-12-31T23:59'],
            'datetime-local with seconds' => ['datetime', '2024-12-31T23:59:59'],
            'datetime without seconds' => ['datetime', '2024-12-31 23:59'],
            'timestamp T separator' => ['timestamp', '2030-06-01T12:00'],
            'enum comma inside value' => ["enum('a,b','c')", 'a,b'],
            'enum doubled quote' => ["enum('x''y','z')", "x'y"],
            'enum backslash' => ["enum('a\\\\b','c')", 'a\\b'],
            'enum escaped quote' => ["enum('x\\'y')", "x'y"],
            'enum unicode' => ["enum('\u{f1}and\u{fa}','\u{65e5}\u{672c}')", "\u{65e5}\u{672c}"],
            'set unicode' => ["set('\u{f1}','\u{e9}')", "\u{f1},\u{e9}"],
            'datetime(3)' => ['datetime(3)', '2024-01-01 00:00:00.123'],
            'timestamp' => ['timestamp', '2030-06-01 12:00:00'],
            'time' => ['time', '838:59:59'],
            'time negative' => ['time', '-12:30'],
            'year' => ['year(4)', '2155'],
            'enum' => ["enum('a','b')", 'b'],
            'enum with quote' => ["enum('it''s','b')", "it's"],
            'set' => ["set('a','b','c')", 'a,c'],
            'json' => ['json', '{"a":1}'],
        ];
    }

    #[DataProvider('valid')]
    public function test_valid_values_are_accepted(string $type, string $value): void
    {
        $this->assertNotSame('', (string) ColumnValue::normalize($this->column($type), $value));
    }

    /** @return array<string, array{string, string}> */
    public static function invalid(): array
    {
        return [
            'int text' => ['int(11)', 'abc'],
            'int decimal' => ['int(11)', '1.5'],
            'int 1abc' => ['int(11)', '1abc'],
            'int spaces' => ['int(11)', ' 1'],
            'int plus' => ['int(11)', '+1'],
            'tinyint above' => ['tinyint(4)', '128'],
            'tinyint below' => ['tinyint(4)', '-129'],
            'unsigned negative' => ['tinyint(3) unsigned', '-1'],
            'unsigned above' => ['tinyint(3) unsigned', '256'],
            'int above' => ['int(11)', '2147483648'],
            'bigint above' => ['bigint(20)', '9223372036854775808'],
            'bigint unsigned above' => ['bigint(20) unsigned', '18446744073709551616'],
            'boolean 2' => ['tinyint(1)', '2'],
            'decimal scale' => ['decimal(5,2)', '1.234'],
            'decimal precision' => ['decimal(5,2)', '1234.5'],
            'decimal unsigned negative' => ['decimal(5,2) unsigned', '-1'],
            'decimal text' => ['decimal(5,2)', '1,5'],
            'decimal scale 0' => ['decimal(10,0)', '1.5'],
            'float text' => ['float', 'NaN'],
            'float unsigned negative' => ['float unsigned', '-1'],
            'bit digits' => ['bit(3)', '102'],
            'bit too wide' => ['bit(3)', '1111'],
            'bit above 63' => ['bit(64)', '1'],
            'varchar long' => ['varchar(3)', 'abcd'],
            'varchar multibyte long' => ['varchar(3)', 'ñañá'],
            'char long' => ['char(2)', 'abc'],
            'tinytext bytes' => ['tinytext', str_repeat('a', 256)],
            'invalid utf8' => ['varchar(10)', "\xC3\x28"],
            'nul byte' => ['varchar(10)', "a\0b"],
            'date impossible' => ['date', '2023-02-30'],
            'date format' => ['date', '31/12/2023'],
            'date leap' => ['date', '2023-02-29'],
            'date zero' => ['date', '0000-00-00'],
            'datetime hour' => ['datetime', '2024-01-01 24:00:00'],
            'datetime date' => ['datetime', '2024-13-01 00:00:00'],
            'datetime fraction' => ['datetime', '2024-01-01 00:00:00.5'],
            'datetime only date' => ['datetime', '2024-01-01'],
            'datetime hour only' => ['datetime', '2024-12-31T23'],
            'datetime short seconds' => ['datetime', '2024-12-31 23:59:5'],
            'datetime trailing newline' => ['datetime', "2024-12-31 23:59\n"],
            'datetime double space' => ['datetime', '2024-12-31  23:59'],
            'datetime no date' => ['datetime', 'T23:59'],
            'datetime hour 25' => ['datetime', '2024-12-31T25:00'],
            'datetime impossible day' => ['datetime', '2024-02-30 10:00'],
            'datetime minute 60' => ['datetime', '2024-12-31 23:60'],
            'datetime second 60' => ['datetime', '2024-12-31 23:59:60'],
            'int trailing newline' => ['int(11)', "1\n"],
            'date trailing newline' => ['date', "2024-01-01\n"],
            'enum split by comma' => ["enum('a,b','c')", 'a'],
            'enum two backslashes' => ["enum('a\\\\b')", 'a\\\\b'],
            'enum malformed unterminated' => ["enum('a','b)", 'a'],
            'enum malformed unquoted' => ['enum(a,b)', 'a'],
            'enum quote inside value' => ["enum('a''b')", 'a'],
            'timestamp low' => ['timestamp', '1969-12-31 23:59:59'],
            'timestamp high' => ['timestamp', '2038-01-19 03:14:08'],
            'time hours' => ['time', '839:00:00'],
            'time minutes' => ['time', '10:60'],
            'year low' => ['year(4)', '1900'],
            'year high' => ['year(4)', '2156'],
            'year digits' => ['year(4)', '99'],
            'enum other' => ["enum('a','b')", 'c'],
            'enum case' => ["enum('a','b')", 'A'],
            'set other' => ["set('a','b')", 'a,x'],
            'set repeated' => ["set('a','b')", 'a,a'],
            'json invalid' => ['json', '{a:1}'],
            'blob' => ['blob', 'x'],
            'varbinary' => ['varbinary(16)', 'x'],
            'geometry' => ['geometry', 'x'],
            'unknown' => ['mysterytype', 'x'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_values_are_rejected_without_conversion(string $type, string $value): void
    {
        $this->expectException(InvalidColumnValue::class);

        ColumnValue::normalize($this->column($type), $value);
    }

    public function test_error_messages_name_the_column_and_never_include_sql(): void
    {
        try {
            ColumnValue::normalize(['name' => 'qty', 'type' => 'tinyint(3) unsigned', 'nullable' => false, 'default' => null, 'extra' => '', 'key' => ''], '300');
            $this->fail('Debía fallar.');
        } catch (InvalidColumnValue $e) {
            $this->assertStringContainsString('«qty»', $e->getMessage());
            $this->assertDoesNotMatchRegularExpression('/select|insert|update|sqlstate/i', $e->getMessage());
        }
    }

    public function test_integers_are_normalized_without_changing_their_value(): void
    {
        $this->assertSame('7', ColumnValue::normalize($this->column('int(11)'), '007'));
        $this->assertSame('-7', ColumnValue::normalize($this->column('int(11)'), '-007'));
        $this->assertSame('0', ColumnValue::normalize($this->column('int(11)'), '-0'));
        $this->assertSame(1, ColumnValue::normalize($this->column('tinyint(1)'), '1'));
        $this->assertSame(5, ColumnValue::normalize($this->column('bit(3)'), '101'));
        $this->assertSame('2024-01-02 03:04:00', ColumnValue::normalize($this->column('datetime'), '2024-01-02T03:04'));
    }

    // --- Vacíos, NULL y valores por defecto ---

    public function test_empty_numeric_is_never_converted_to_zero(): void
    {
        $this->assertSame([true, null], ColumnValue::forWrite($this->column('int(11)', nullable: true), '', true));

        $this->expectException(InvalidColumnValue::class);
        ColumnValue::forWrite($this->column('int(11)', nullable: false), '', true);
    }

    public function test_empty_numeric_uses_the_default_only_when_inserting(): void
    {
        $column = $this->column('int(11)', nullable: false, default: '5');

        $this->assertSame([false, null], ColumnValue::forWrite($column, '', true));

        $this->expectException(InvalidColumnValue::class);
        ColumnValue::forWrite($column, '', false);
    }

    public function test_empty_text_is_an_empty_string_and_not_null(): void
    {
        $this->assertSame([true, ''], ColumnValue::forWrite($this->column('varchar(5)', nullable: true), '', true));
        $this->assertSame([true, ''], ColumnValue::forWrite($this->column('varchar(5)', nullable: true), '', false));
        $this->assertSame([true, ''], ColumnValue::forWrite($this->column('varchar(5)', default: 'x'), '', true));
        $this->assertSame([true, ''], ColumnValue::forWrite($this->column('varchar(5)', default: 'x'), '', false));
    }

    public function test_empty_values_for_unsupported_types_leave_the_column_untouched(): void
    {
        $this->assertSame([false, null], ColumnValue::forWrite($this->column('blob'), '', true));
        $this->assertSame([false, null], ColumnValue::forWrite($this->column('blob'), '', false));
    }

    public function test_generated_columns_are_detected_without_matching_default_generated(): void
    {
        foreach (['VIRTUAL GENERATED', 'STORED GENERATED', 'PERSISTENT', 'virtual generated'] as $extra) {
            $this->assertTrue(ColumnValue::isGenerated($this->column('int', extra: $extra)), $extra);
        }
        foreach (['', 'auto_increment', 'DEFAULT_GENERATED', 'on update current_timestamp()'] as $extra) {
            $this->assertFalse(ColumnValue::isGenerated($this->column('int', extra: $extra)), $extra);
        }
    }
}
