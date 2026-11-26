<?php

declare(strict_types=1);

namespace App\Jobs\Probes;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Redis;

// Só para os testes: na primeira vez, o worker morre com SIGKILL no
// meio do job, como num OOM do sistema. Na segunda, roda.
final class KillOnce implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        if (Redis::setnx('probe:killed-once', time())) {
            exec('kill -9 ' . getmypid());
            sleep(5);
        }

        Redis::rpush('probe:ran', 'kill-once:' . time());
    }
}
