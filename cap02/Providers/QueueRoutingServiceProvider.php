<?php

declare(strict_types=1);

namespace App\Providers;

use App\Jobs\GenerateSalesReport;
use App\Jobs\NotifyOrderShipped;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

// O destino de cada job num lugar só (capítulo 2).
final class QueueRoutingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Queue::route([
            NotifyOrderShipped::class => 'emails',
            GenerateSalesReport::class => 'reports',
        ]);
    }
}
