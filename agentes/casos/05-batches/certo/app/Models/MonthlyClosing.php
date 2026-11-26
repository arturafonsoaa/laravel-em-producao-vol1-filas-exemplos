<?php

declare(strict_types=1);

namespace App\Models;

use App\Jobs\SendClosingReport;
use Illuminate\Bus\Batch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

final class MonthlyClosing extends Model
{
    protected $guarded = [];

    // then: todos os jobs deram certo, talvez depois de um retry
    public function complete(Batch $batch): void
    {
        // o then também roda num batch cancelado
        if ($batch->cancelled()) {
            return;
        }

        $this->update(['status' => 'done', 'missing' => 0]);

        // o relatório vai num job: o callback roda dentro do tempo
        // do último job do batch
        SendClosingReport::dispatch($this);
    }

    // finally: todo job rodou uma vez, com ou sem falha
    public function review(Batch $batch): void
    {
        if ($batch->cancelled() || $batch->pendingJobs === 0) {
            return;
        }

        // pendingJobs, aqui, são os jobs que falharam
        $this->update([
            'status' => 'incomplete',
            'missing' => $batch->pendingJobs,
        ]);

        Log::error("fechamento {$this->month} incompleto", [
            'batch' => $batch->id,
            'falhas' => $batch->pendingJobs,
        ]);
    }

    public function cancel(): void
    {
        Bus::findBatch($this->batch_id)?->cancel();

        $this->update(['status' => 'cancelled']);
    }
}
