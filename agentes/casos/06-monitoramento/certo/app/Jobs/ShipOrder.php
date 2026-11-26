<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;

#[Tries(3)]
final class ShipOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    // para achar no Horizon os envios de cada transportadora
    public function tags(): array
    {
        return [
            'shipping',
            "carrier:{$this->order->carrier}",
            // tags() substitui as automáticas: repõe a do pedido
            Order::class . ":{$this->order->id}",
        ];
    }

    public function handle(): void
    {
        // ...
    }
}
