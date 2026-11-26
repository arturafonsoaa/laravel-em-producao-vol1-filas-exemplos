<?php

declare(strict_types=1);

use App\Actions\CloseMonth;
use App\Models\MonthlyClosing;
use Illuminate\Support\Facades\Schedule;

// fechamento no primeiro dia do mês, às 2h
Schedule::call(function (): void {
    $closing = MonthlyClosing::create([
        'month' => now()->subMonth()->format('Y-m'),
        'status' => 'processing',
    ]);

    app(CloseMonth::class)($closing);
})->monthlyOn(1, '02:00');

// batches presos ficam 3 dias: dá tempo de tratar a falha e rodar o
// queue:retry-batch antes de o registro sumir
Schedule::command('queue:prune-batches --hours=48 --unfinished=72')
    ->daily();
