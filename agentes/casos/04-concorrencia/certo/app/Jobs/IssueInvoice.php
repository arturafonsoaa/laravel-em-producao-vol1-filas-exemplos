<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use App\Services\InvoiceApi;
use App\Services\InvoiceRejected;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

#[RetryFor(minutes: 10)]
#[MaxExceptions(3)]
#[Timeout(30)]
#[Backoff([10, 30])]
final class IssueInvoice implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
        public readonly string $series = '1',
    ) {}

    public function middleware(): array
    {
        return [
            new FailOnException([InvoiceRejected::class]),
            // um job por pedido; o lock expira se o worker morrer
            new WithoutOverlapping($this->order->id)
                ->releaseAfter(10)
                ->expireAfter(60),
        ];
    }

    public function handle(InvoiceApi $api): void
    {
        // o pedido foi lido antes do lock; relê dentro dele
        $this->order->refresh();

        if ($this->order->invoice_status === 'issued') {
            return;
        }

        // payload antigo não tem $series
        $series = $this->series ?? '1';

        $this->order->update([
            'invoice_status' => 'issued',
            'invoice_number' => $api->issue($this->order, $series),
        ]);
    }

    public function failed(?Throwable $e): void
    {
        // só estado local; quem avisa é o Queue::failing
        $this->order->update(['invoice_status' => 'failed']);
    }
}
