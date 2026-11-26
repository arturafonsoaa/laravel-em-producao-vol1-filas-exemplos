<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Report;
use App\Services\ReportBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

// relatório de vendas por período, pedido pelo painel
#[Tries(3)]
#[Timeout(120)]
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
