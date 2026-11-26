<?php

declare(strict_types=1);

namespace App\Jobs\Probes;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Redis;

// Só para os testes: dorme o tempo pedido e registra que rodou, com o
// PID do worker. Um sinal interrompe o sleep() do PHP; o laço retoma
// a espera até completar o tempo.
final class Sleeper implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $seconds,
        public readonly string $label = 'sleeper',
    ) {}

    public function handle(): void
    {
        Redis::rpush('probe:started', $this->label);
        $until = microtime(true) + $this->seconds;
        while (($left = $until - microtime(true)) > 0) {
            usleep((int) ($left * 1_000_000));
        }
        Redis::rpush('probe:ran', "{$this->label}:".getmypid());
    }
}
