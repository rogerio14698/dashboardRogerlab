<?php

namespace App\Policies;

use App\Domain\Authorization\Permission;
use App\Models\GestionContenido;
use App\Models\User;

class GestionContenidoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ContentView);
    }

    public function view(User $user, GestionContenido $web): bool
    {
        return $user->hasPermission(Permission::ContentView);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ContentManage);
    }

    public function update(User $user, GestionContenido $web): bool
    {
        return $user->hasPermission(Permission::ContentManage);
    }

    public function delete(User $user, GestionContenido $web): bool
    {
        return $user->hasPermission(Permission::ContentManage);
    }
}
