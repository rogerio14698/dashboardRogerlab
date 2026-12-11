<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DropGestionContenidosMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'migrations/2026_12_11_000002_drop_gestion_contenidos_table.php';

    public function test_up_drops_the_table_and_down_recreates_the_original_empty_structure(): void
    {
        $this->assertFalse(Schema::hasTable('gestion_contenidos'));

        (require database_path(self::FILE))->down();

        $this->assertTrue(Schema::hasTable('gestion_contenidos'));
        $this->assertSame(
            ['id', 'name', 'database_name', 'upload_path', 'driver', 'host', 'port', 'username', 'password', 'is_active', 'created_at', 'updated_at'],
            Schema::getColumnListing('gestion_contenidos'),
        );

        (require database_path(self::FILE))->up();

        $this->assertFalse(Schema::hasTable('gestion_contenidos'));
    }
}
