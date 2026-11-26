<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Report;
use App\Services\ReportBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Connection;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

// relatório de vendas por período, pedido pelo painel. Se estourar o
// tempo uma vez, estoura de novo: falha e avisa em vez de repetir.
#[Connection('redis-long')]
#[Tries(3)]
#[Timeout(120)]
#[FailOnTimeout]
final class GenerateReport implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Report $report,
    ) {}

    public function handle(ReportBuilder $builder): void
    {
        $path = $builder->build($this->report);

        $this->report->update([
            'path' => $path,
            'status' => 'ready',
        ]);
    }
}
