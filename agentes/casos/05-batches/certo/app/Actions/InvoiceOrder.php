<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\IssueInvoice;
use App\Jobs\SendInvoiceEmail;
use App\Models\Order;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

final class InvoiceOrder
{
    public function __invoke(Order $order): void
    {
        Bus::chain([
            new IssueInvoice($order),
            new SendInvoiceEmail($order),
        ])
            ->catch(static fn (Throwable $e) => Log::error(
                "nota do pedido {$order->id} parou",
                ['erro' => $e->getMessage()],
            ))
            ->dispatch();
    }
}
