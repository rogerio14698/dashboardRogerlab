<?php

use App\Domain\Authorization\Permission;

/*
| Permisos concedidos a cada rol. Un usuario sin rol (o con un rol no definido aquí) no tiene permisos.
| Para incorporar roles nuevos basta con añadir una entrada; los controladores no cambian.
*/
return [
    'roles' => [
        'admin' => array_map(static fn (Permission $permission): string => $permission->value, Permission::cases()),
    ],
];
