<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\LoadClosingInvoices;
use App\Models\MonthlyClosing;
use App\Models\Order;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;

final class CloseMonth
{
    public function __invoke(MonthlyClosing $closing): ?Batch
    {
        $loaders = $this->loaders(
            (int) config('closing.chunk', 1000),
        );

        if ($loaders === []) {
            $closing->update(['status' => 'done']);

            return null;
        }

        $batch = Bus::batch($loaders)
            ->name("fechamento {$closing->month}")
            ->allowFailures()
            ->then(static fn (Batch $batch) =>
                $closing->complete($batch))
            ->finally(static fn (Batch $batch) =>
                $closing->review($batch))
            ->dispatch();

        $closing->update(['batch_id' => $batch->id]);

        return $batch;
    }

    /** @return list<LoadClosingInvoices> */
    private function loaders(int $size): array
    {
        $pending = Order::where('invoice_status', 'pending');
        $min = $pending->clone()->min('id');
        $max = $pending->clone()->max('id');

        if ($min === null) {
            return [];
        }

        $loaders = [];

        for ($from = (int) $min; $from <= $max; $from += $size) {
            $loaders[] = new LoadClosingInvoices(
                $from,
                $from + $size - 1,
            );
        }

        return $loaders;
    }
}
