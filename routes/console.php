<?php

use Illuminate\Support\Facades\Schedule;

// Los bloqueos de withoutOverlapping() usan la caché (tabla cache_locks con CACHE_STORE=database); su caducidad
// en minutos evita que un proceso muerto deje la tarea parada 24 h. Comprobar con `php artisan ops:check-locks`.
Schedule::command('monitor:system')->everyMinute()->withoutOverlapping(5);
Schedule::command('monitor:uptime')->everyFiveMinutes()->withoutOverlapping(15);
Schedule::command('monitor:seo')->everyFifteenMinutes()->withoutOverlapping(30);
Schedule::command('monitor:docker')->everyFiveMinutes()->withoutOverlapping(15);
Schedule::command('monitor:n8n')->everyTenMinutes()->withoutOverlapping(20);
Schedule::command('backup:prune')->dailyAt('04:30')->withoutOverlapping(120);
Schedule::command('monitor:prune')->dailyAt('04:00')->withoutOverlapping(120);
