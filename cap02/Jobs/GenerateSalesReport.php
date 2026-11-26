<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

// Job longo, na queue 'reports' (capítulo 2). O destino vem do
// Queue::route() do QueueRoutingServiceProvider.
final class GenerateSalesReport implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $month,
    ) {}

    public function handle(): void
    {
        Log::info("relatório de vendas de {$this->month}");
    }
}
