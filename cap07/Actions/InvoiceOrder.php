<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\IssueInvoice;
use App\Jobs\SendInvoiceEmail;
use App\Models\Order;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

// Emite a nota de um pedido e, só depois, manda a nota ao cliente.
//
// Se um elo falha, os seguintes não rodam e o catch é chamado. Um
// queue:retry do elo que falhou retoma a chain dali: o payload dele
// carrega os elos que faltam (seção 7.1).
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
