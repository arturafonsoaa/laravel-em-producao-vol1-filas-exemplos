<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use App\Services\InvoiceApi;
use App\Services\InvoiceRejected;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

// O IssueInvoice do capítulo 7, com tags para o Horizon (seção 8.4).
//
// Sem o método tags(), o Horizon marca o job com App\Models\Order:{id}
// sozinho. Com ele, só valem as tags que o método devolve: a do
// pedido precisa estar na lista, ou some.
#[RetryFor(minutes: 10)]
#[MaxExceptions(3)]
#[Timeout(30)]
#[Backoff([10, 30])]
final class IssueInvoice implements ShouldQueue
{
    use Batchable;
    use Queueable;

    public function __construct(
        public readonly Order $order,
        public readonly string $series = '1',
    ) {}

    public function tags(): array
    {
        return [
            Order::class . ':' . $this->order->id,
            "series:{$this->series}",
        ];
    }

    public function middleware(): array
    {
        return [
            new SkipIfBatchCancelled,
            new FailOnException([InvoiceRejected::class]),
            new WithoutOverlapping($this->order->id)
                ->releaseAfter(10)
                ->expireAfter(60),
        ];
    }

    public function handle(InvoiceApi $api): void
    {
        $this->order->refresh();

        if ($this->order->invoice_status === 'issued') {
            return;
        }

        $this->order->update([
            'invoice_status' => 'issued',
            'invoice_number' => $api->issue($this->order, $this->series),
        ]);
    }

    public function failed(?Throwable $e): void
    {
        $this->order->update(['invoice_status' => 'failed']);
    }
}
