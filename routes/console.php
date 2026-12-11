<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('monitor:system')->everyMinute()->withoutOverlapping();
Schedule::command('monitor:uptime')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('monitor:seo')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('monitor:docker')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('monitor:n8n')->everyTenMinutes()->withoutOverlapping();
