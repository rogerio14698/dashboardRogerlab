<?php

namespace Tests\Feature;

use App\Domain\Authorization\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/** N-03: usa la configuración real de config/permissions.php, sin definir roles de prueba. */
class RolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_only_defined_role_is_admin(): void
    {
        $this->assertSame(['admin'], array_keys(config('permissions.roles')));
    }

    public function test_admin_keeps_every_permission(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertSame(
            array_map(fn (Permission $p) => $p->value, Permission::cases()),
            config('permissions.roles.admin'),
        );

        foreach (Permission::cases() as $permission) {
            $this->assertTrue(Gate::forUser($admin)->allows($permission->value), $permission->value);
        }
    }

    public function test_viewer_unknown_empty_and_missing_roles_get_no_permissions(): void
    {
        foreach (['viewer', 'desconocido', 'ADMIN', ' admin', '', null] as $role) {
            $user = User::factory()->create(['role' => $role]);

            foreach (Permission::cases() as $permission) {
                $this->assertFalse(Gate::forUser($user)->allows($permission->value), "{$permission->value} con rol ".var_export($role, true));
            }
        }
    }

    public function test_users_without_a_real_role_cannot_open_the_database_explorer_or_the_dashboard(): void
    {
        foreach (['viewer', 'desconocido', null] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)->get('/data-base')->assertForbidden();
            $this->actingAs($user)->get('/dashboard')->assertForbidden();
            $this->actingAs($user)->post('/data-base/row', [])->assertForbidden();
        }
    }
}
