<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;

// Carrega no batch os IssueInvoice de uma faixa de ids (seção 7.4).
// O request que fecha o mês só despacha estes jobs; a consulta aos
// pedidos e o push dos milhares de jobs ficam no worker.
#[Tries(3)]
final class LoadClosingInvoices implements ShouldQueue
{
    use Batchable;
    use Queueable;

    public function __construct(
        public readonly int $fromId,
        public readonly int $toId,
    ) {}

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled];
    }

    public function handle(): void
    {
        $jobs = Order::query()
            ->whereBetween('id', [$this->fromId, $this->toId])
            ->where('invoice_status', 'pending')
            ->get()
            ->map(fn (Order $order) => new IssueInvoice($order));

        // add() soma os jobs a pending_jobs enquanto este
        // job ainda conta como pendente: o batch não chega
        // a zero na carga
        $this->batch()->add($jobs);
    }
}
