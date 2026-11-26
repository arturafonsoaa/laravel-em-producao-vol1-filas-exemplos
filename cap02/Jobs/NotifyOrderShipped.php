<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

// Job curto, que não pode esperar atrás dos relatórios (capítulo 2).
// O destino, a queue 'emails', vem do Queue::route() do
// QueueRoutingServiceProvider.
final class NotifyOrderShipped implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $orderId,
    ) {}

    public function handle(): void
    {
        Log::info("aviso de envio do pedido {$this->orderId}");
    }
}
