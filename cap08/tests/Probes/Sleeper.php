<?php

declare(strict_types=1);

namespace App\Jobs\Probes;

use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Redis;

// Só para os testes: dorme o tempo pedido e registra que rodou.
final class Sleeper implements ShouldQueue
{
    use Batchable;
    use Queueable;

    public function __construct(
        public readonly int $seconds,
    ) {}

    public function handle(): void
    {
        sleep($this->seconds);
        Redis::rpush('probe:ran', "sleeper:{$this->seconds}");
    }
}
