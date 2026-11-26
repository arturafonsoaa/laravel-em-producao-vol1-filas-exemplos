<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\MonthlyClosing;
use App\Services\Mailbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;

#[Tries(3)]
final class SendClosingReport implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly MonthlyClosing $closing,
    ) {}

    public function handle(): void
    {
        Mailbox::send(
            'financeiro@example.com',
            "Fechamento {$this->closing->month}: notas emitidas",
        );
    }
}
