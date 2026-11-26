<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

// Job de uma fila SQS FIFO (capítulo 2). Os movimentos de um produto
// precisam ser aplicados na ordem; produtos diferentes, não.
final class UpdateStock implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $productId,
        public readonly int $quantity,
        public readonly string $movementId,
    ) {}

    // mesmo produto: um job por vez, na ordem do dispatch
    public function messageGroup(): string
    {
        return "product-{$this->productId}";
    }

    // o mesmo movimento enviado de novo em até 5 min é descartado
    public function deduplicationId(): string
    {
        return "movement-{$this->movementId}";
    }

    public function handle(): void
    {
        Log::info(
            "produto {$this->productId}: {$this->quantity}"
            . " (movimento {$this->movementId})"
        );
    }
}
