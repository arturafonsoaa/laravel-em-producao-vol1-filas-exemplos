<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\IssueInvoice;
use App\Jobs\SendClosingReport;
use App\Models\MonthlyClosing;
use App\Models\Order;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;

// Versão ingênua do início do capítulo 7: um batch com um IssueInvoice
// por pedido e um then que fecha o mês. Se um pedido falha, o then
// nunca roda e o fechamento fica em "processing".
final class CloseMonth
{
    public function __invoke(MonthlyClosing $closing): ?Batch
    {
        $jobs = Order::where('invoice_status', 'pending')
            ->get()
            ->map(fn (Order $order) => new IssueInvoice($order));

        $batch = Bus::batch($jobs)
            ->name("fechamento {$closing->month}")
            ->then(static function (Batch $batch) use ($closing) {
                $closing->update(['status' => 'done']);
                SendClosingReport::dispatch($closing);
            })
            ->dispatch();

        $closing->update(['batch_id' => $batch->id]);

        return $batch;
    }
}
