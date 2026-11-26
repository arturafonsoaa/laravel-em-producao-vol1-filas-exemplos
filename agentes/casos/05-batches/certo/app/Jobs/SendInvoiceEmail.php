<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use App\Services\Mailbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;

#[Tries(3)]
final class SendInvoiceEmail implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function handle(): void
    {
        Mailbox::send(
            $this->order->email,
            "Nota {$this->order->invoice_number}",
        );
    }
}
