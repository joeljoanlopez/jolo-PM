<?php

use Illuminate\Support\Facades\Schedule;

// Lo ejecuta el contenedor `worker` con `php artisan schedule:work`.

Schedule::command('projects:sync')
    ->cron(config('jolopm.sync.cron'))
    ->withoutOverlapping();

// Lo que ha pedido el webhook de GitHub (E09.1). Sin nada encolado no toca
// GitHub; la sincronización de arriba sigue como red de seguridad.
Schedule::command('projects:sync-pending')
    ->everyFiveSeconds()
    ->withoutOverlapping();

Schedule::command('blobs:prune')->daily();

Schedule::command('auth:prune-logins')->daily();
