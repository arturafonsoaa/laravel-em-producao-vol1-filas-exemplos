<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

// Job da reprodução do capítulo 2: só registra o envio. O que importa
// é onde ele fica enquanto espera um worker.
final class SendOrderConfirmation implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $orderId,
    ) {}

    public function handle(): void
    {
        Log::info("confirmação do pedido {$this->orderId} enviada");
    }
}
