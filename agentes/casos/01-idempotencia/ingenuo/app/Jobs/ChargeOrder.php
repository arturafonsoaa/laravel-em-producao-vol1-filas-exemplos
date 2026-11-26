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
