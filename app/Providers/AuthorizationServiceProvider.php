<?php

namespace App\Providers;

use App\Domain\Authorization\Permission;
use App\Models\GestionContenido;
use App\Models\User;
use App\Policies\GestionContenidoPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AuthorizationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, static fn (User $user): bool => $user->hasPermission($permission));
        }

        Gate::policy(GestionContenido::class, GestionContenidoPolicy::class);
    }
}
