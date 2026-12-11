<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class AddRoleToUsersMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'migrations/2026_12_11_000001_add_role_to_users_table.php';

    /** Deja la tabla users como estaba antes de la migración y la rellena con los correos indicados. */
    private function prepare(array $emails, string $adminEmail): void
    {
        (require database_path(self::FILE))->down();
        DB::table('users')->truncate();
        config(['monitoring.admin_email' => $adminEmail]);

        foreach ($emails as $email) {
            DB::table('users')->insert(['name' => 'U', 'email' => $email, 'password' => 'x']);
        }
    }

    private function migrate(): void
    {
        (require database_path(self::FILE))->up();
    }

    private function roleOf(string $email): ?string
    {
        return DB::table('users')->where('email', $email)->value('role');
    }

    public function test_a_single_user_matching_the_configured_email_becomes_the_administrator(): void
    {
        $this->prepare(['Unico@example.test'], 'unico@example.test');

        $this->migrate();

        $this->assertSame('admin', $this->roleOf('Unico@example.test'));
    }

    public function test_a_single_user_not_matching_the_configured_email_aborts_without_changes(): void
    {
        $this->prepare(['unico@example.test'], 'configurado@example.test');

        try {
            $this->migrate();
            $this->fail('La migración debía abortar.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ADMIN_EMAIL', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('users', 'role'));
    }

    public function test_with_several_users_only_the_one_matching_the_configured_email_is_admin(): void
    {
        $this->prepare(['otro@example.test', 'Admin@Example.test', 'tercero@example.test'], 'admin@example.test');

        $this->migrate();

        $this->assertSame('admin', $this->roleOf('Admin@Example.test'));
        $this->assertNull($this->roleOf('otro@example.test'));
        $this->assertNull($this->roleOf('tercero@example.test'));
    }

    public function test_a_matching_email_wins_over_the_single_user_rule(): void
    {
        $this->prepare(['admin@example.test'], 'admin@example.test');

        $this->migrate();

        $this->assertSame(1, User::where('role', 'admin')->count());
    }

    public function test_several_users_without_a_match_abort_before_changing_the_table(): void
    {
        $this->prepare(['a@example.test', 'b@example.test'], 'configurado@example.test');

        try {
            $this->migrate();
            $this->fail('La migración debía abortar.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ADMIN_EMAIL', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('users', 'role'));
    }

    public function test_several_users_with_an_empty_configured_email_abort(): void
    {
        $this->prepare(['a@example.test', 'b@example.test'], '');

        $this->expectException(RuntimeException::class);

        $this->migrate();
    }

    public function test_an_ambiguous_match_aborts_without_changes(): void
    {
        $this->prepare(['admin@example.test', 'ADMIN@example.test'], 'admin@example.test');

        try {
            $this->migrate();
            $this->fail('La migración debía abortar.');
        } catch (RuntimeException) {
            $this->assertFalse(Schema::hasColumn('users', 'role'));
        }
    }

    public function test_without_users_the_column_is_added_and_nobody_is_admin(): void
    {
        $this->prepare([], 'admin@example.test');

        $this->migrate();

        $this->assertTrue(Schema::hasColumn('users', 'role'));
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_the_column_has_no_default_role(): void
    {
        $this->prepare([], 'admin@example.test');
        $this->migrate();

        DB::table('users')->insert(['name' => 'N', 'email' => 'nuevo@example.test', 'password' => 'x']);

        $this->assertNull($this->roleOf('nuevo@example.test'));
    }
}
