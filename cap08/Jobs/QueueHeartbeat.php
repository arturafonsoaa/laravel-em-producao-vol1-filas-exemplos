<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Cache;

// O heartbeat da seção 8.6. O monitor:queues grava no cache a hora em
// que despachou o job e a hora do primeiro heartbeat que ainda não
// rodou; o job apaga as duas chaves quando roda. Chave velha demais
// quer dizer que nenhum worker pegou o job: worker morto, queue sem
// worker, Horizon parado.
#[Tries(1)]
final class QueueHeartbeat implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $key,
        public readonly string $since,
    ) {}

    public function handle(): void
    {
        Cache::forget($this->key);
        Cache::forget($this->since);
    }
}
