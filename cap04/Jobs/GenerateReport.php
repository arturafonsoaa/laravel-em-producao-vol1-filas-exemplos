<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;

// Reprodução do incidente 01: o job leva 25 s, e o timeout é
// 30 s. Com retry_after menor que 25, a queue entrega o job a
// outro worker enquanto o primeiro ainda roda.
#[Tries(3)]
#[Timeout(30)]
final class GenerateReport implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $reportId,
    ) {}

    public function handle(): void
    {
        $attempt = $this->attempts();

        Log::info("report {$this->reportId}: início, "
            . "tentativa {$attempt}");

        sleep(25);

        Log::info("report {$this->reportId}: fim, "
            . "tentativa {$attempt}");
    }
}
