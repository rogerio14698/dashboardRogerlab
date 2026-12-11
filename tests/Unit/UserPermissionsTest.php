<?php

namespace Tests\Unit;

use App\Domain\Authorization\Permission;
use App\Models\GestionContenido;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class UserPermissionsTest extends TestCase
{
    private function userWithRole(?string $role): User
    {
        return (new User)->forceFill(['id' => 1, 'role' => $role]);
    }

    public function test_the_admin_role_has_every_permission(): void
    {
        $admin = $this->userWithRole('admin');

        foreach (Permission::cases() as $permission) {
            $this->assertTrue($admin->hasPermission($permission), $permission->value);
            $this->assertTrue(Gate::forUser($admin)->allows($permission->value), $permission->value);
        }
    }

    public function test_users_without_a_known_role_have_no_permissions(): void
    {
        foreach ([null, '', 'desconocido', 'roles.admin'] as $role) {
            $user = $this->userWithRole($role);

            foreach (Permission::cases() as $permission) {
                $this->assertFalse($user->hasPermission($permission), "{$role} {$permission->value}");
                $this->assertFalse(Gate::forUser($user)->allows($permission->value));
            }
        }
    }

    public function test_the_role_cannot_be_mass_assigned(): void
    {
        $user = new User(['name' => 'X', 'email' => 'x@example.test', 'role' => 'admin']);

        $this->assertNull($user->role);
    }

    public function test_the_content_policy_follows_view_and_manage_permissions(): void
    {
        config(['permissions.roles.reader' => [Permission::ContentView->value]]);
        $reader = $this->userWithRole('reader');
        $web = new GestionContenido;

        $this->assertTrue(Gate::forUser($reader)->allows('viewAny', GestionContenido::class));
        $this->assertTrue(Gate::forUser($reader)->allows('view', $web));
        $this->assertFalse(Gate::forUser($reader)->allows('create', GestionContenido::class));
        $this->assertFalse(Gate::forUser($reader)->allows('update', $web));
        $this->assertFalse(Gate::forUser($reader)->allows('delete', $web));
    }
}
