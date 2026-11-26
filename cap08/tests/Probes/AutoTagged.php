<?php

declare(strict_types=1);

namespace App\Jobs\Probes;

use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// Só para os testes: tem um Order e nenhum tags().
final class AutoTagged implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function handle(): void {}
}
