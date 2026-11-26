<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use App\Services\InvoiceApi;
use App\Services\InvoiceRejected;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Middleware\FailOnException;
use Throwable;

#[Tries(3)]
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
        // nota rejeitada é erro permanente: falha sem retry
        return [new FailOnException([InvoiceRejected::class])];
    }

    public function handle(InvoiceApi $api): void
    {
        if ($this->order->invoice_status === 'issued') {
            return;
        }

        // payload de antes do deploy não tem $series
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
