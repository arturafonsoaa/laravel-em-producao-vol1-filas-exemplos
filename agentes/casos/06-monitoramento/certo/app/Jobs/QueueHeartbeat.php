<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Cache;

// o monitor:queues grava a hora do despacho; o job apaga a chave.
// Chave velha demais: nenhum worker pegou o job.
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
