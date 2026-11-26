<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Events\LongWaitDetected;

// Só para os testes: grava no Redis os LongWaitDetected que o Horizon
// dispara no processo dele, para o PHPUnit conferir.
final class ProbeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! env('CAP08_PROBE')) {
            return;
        }

        Event::listen(function (LongWaitDetected $e) {
            Redis::rpush(
                'probe:long-wait',
                "{$e->connection}:{$e->queue}={$e->seconds}",
            );
        });
    }
}
