<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AddRoleToUsersMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function rollbackMigration(): void
    {
        $migration = require database_path('migrations/2026_12_11_000001_add_role_to_users_table.php');
        $migration->down();
        DB::table('users')->truncate();
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_11_000001_add_role_to_users_table.php'))->up();
    }

    public function test_the_configured_administrator_receives_the_admin_role_and_others_do_not(): void
    {
        config(['monitoring.admin_email' => 'Admin@Example.test']);
        $this->rollbackMigration();
        DB::table('users')->insert([
            ['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'x'],
            ['name' => 'Otro', 'email' => 'otro@example.test', 'password' => 'x'],
        ]);

        $this->runMigration();

        $this->assertSame('admin', User::where('email', 'admin@example.test')->value('role'));
        $this->assertNull(User::where('email', 'otro@example.test')->value('role'));
    }

    public function test_a_single_existing_user_keeps_access_when_the_configured_email_does_not_match(): void
    {
        config(['monitoring.admin_email' => 'configurado@example.test']);
        $this->rollbackMigration();
        DB::table('users')->insert(['name' => 'Unico', 'email' => 'unico@example.test', 'password' => 'x']);

        $this->runMigration();

        $this->assertSame('admin', User::where('email', 'unico@example.test')->value('role'));
    }

    public function test_no_role_is_granted_when_the_owner_cannot_be_identified(): void
    {
        config(['monitoring.admin_email' => 'configurado@example.test']);
        $this->rollbackMigration();
        DB::table('users')->insert([
            ['name' => 'A', 'email' => 'a@example.test', 'password' => 'x'],
            ['name' => 'B', 'email' => 'b@example.test', 'password' => 'x'],
        ]);

        $this->runMigration();

        $this->assertSame(0, User::whereNotNull('role')->count());
    }
}
