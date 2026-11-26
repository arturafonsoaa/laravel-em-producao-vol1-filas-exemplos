<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// Seção 8.6: heartbeat das queues. O ping avisa um serviço externo de
// que o scheduler está vivo; se o ping para, o serviço alerta.
Schedule::command('monitor:queues')
    ->everyMinute()
    ->onOneServer()
    ->pingOnSuccess(config('services.ops.heartbeat_url'));

// Seção 8.7: batches abertos há tempo demais.
Schedule::command('monitor:batches')->hourly();

// Seção 8.3: métricas do painel do Horizon.
Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Seção 8.6: o alerta de tamanho do framework.
Schedule::command('queue:monitor redis:default --max=1000')
    ->everyMinute();
