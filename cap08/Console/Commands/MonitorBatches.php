<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Notifications\QueueAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Seção 8.7. Avisa dos batches abertos há mais tempo que
// config('monitoring.batch_hours'). Pega o batch que espera um worker
// morto e o batch incompleto do capítulo 7, que espera um
// queue:retry-batch.
final class MonitorBatches extends Command
{
    protected $signature = 'monitor:batches';

    protected $description = 'Alerta sobre batches abertos há '
        . 'tempo demais';

    public function handle(): void
    {
        $since = now()
            ->subHours(config('monitoring.batch_hours'))
            ->getTimestamp();

        $open = DB::table('job_batches')
            ->whereNull('finished_at')
            ->where('created_at', '<', $since)
            ->get(['id', 'name', 'pending_jobs']);

        if ($open->isEmpty()) {
            return;
        }

        Notification::route('mail', config('services.ops.mail'))
            ->notify(new QueueAlert(
                "{$open->count()} batch(es) aberto(s)",
                $open->map(fn (object $b) => "{$b->name} ({$b->id}): "
                    . "{$b->pending_jobs} job(s) pendente(s)")->all(),
            ));
    }
}
