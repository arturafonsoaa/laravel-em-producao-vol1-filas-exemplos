<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Http;

// Versão ingênua: a guarda de estado do capítulo 3. Ela protege o
// pedido já cobrado, mas não a janela entre a cobrança e o update():
// se a resposta se perde ou o worker morre ali, o job roda de novo e
// cobra outra vez. A versão certa está em ../Jobs/ChargeOrder.php.
#[Tries(3)]
#[Backoff(10)]
#[Timeout(30)]
final class ChargeOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function handle(): void
    {
        if ($this->order->charge_status === 'charged') {
            return;
        }

        Http::baseUrl(config('services.gateway.url'))
            ->connectTimeout(5)
            ->timeout(20)
            ->post('charges', [
                'amount' => $this->order->total_cents,
                'reference' => "order-{$this->order->id}",
            ])
            ->throw();

        $this->order->update(['charge_status' => 'charged']);
    }
}
