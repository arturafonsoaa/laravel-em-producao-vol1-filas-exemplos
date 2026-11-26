<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// heartbeat das queues. O ping avisa um serviço externo de que o
// scheduler está vivo; se o ping para, o serviço alerta.
Schedule::command('monitor:queues')
    ->everyMinute()
    ->onOneServer()
    ->pingOnSuccess(config('services.ops.heartbeat_url'));

// métricas do painel do Horizon
Schedule::command('horizon:snapshot')->everyFiveMinutes();
