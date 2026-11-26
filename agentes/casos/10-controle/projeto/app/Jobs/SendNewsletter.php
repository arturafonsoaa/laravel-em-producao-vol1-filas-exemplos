<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\NewsletterStatus;
use App\Models\Newsletter;
use App\Models\Subscriber;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

/**
 * Coordenador: divide os assinantes em lotes pequenos e dispara um batch de SendNewsletterChunk.
 */
final class SendNewsletter implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const CHUNK_SIZE = 100;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Newsletter $newsletter)
    {
        $this->onQueue('newsletter');
    }

    public function handle(): void
    {
        // Transição atômica: dois dispatches seguidos não geram dois envios.
        // Aceita Failed para permitir reenviar; os já entregues são pulados via newsletter_deliveries.
        $claimed = Newsletter::query()
            ->whereKey($this->newsletter->getKey())
            ->whereIn('status', [NewsletterStatus::Draft->value, NewsletterStatus::Failed->value])
            ->update(['status' => NewsletterStatus::Sending->value]);

        if ($claimed === 0) {
            return;
        }

        $newsletterId = $this->newsletter->getKey();

        $batch = Bus::batch([])
            ->name("newsletter-{$newsletterId}")
            ->onQueue('newsletter')
            ->allowFailures()
            ->finally(static function (Batch $batch) use ($newsletterId): void {
                $failed = $batch->failedJobs > 0;

                Newsletter::query()->whereKey($newsletterId)->update([
                    'status' => $failed ? NewsletterStatus::Failed->value : NewsletterStatus::Sent->value,
                    'sent_at' => $failed ? null : now(),
                ]);

                if ($failed) {
                    Log::warning('Newsletter terminou com lotes falhos', [
                        'newsletter_id' => $newsletterId,
                        'failed_jobs' => $batch->failedJobs,
                    ]);
                }
            })
            ->dispatch();

        Subscriber::query()->active()->chunkById(self::CHUNK_SIZE, function ($subscribers) use ($batch): void {
            $batch->add(new SendNewsletterChunk($this->newsletter, $subscribers->modelKeys()));
        });

        // Sem assinantes ativos o batch nunca finalizaria sozinho.
        if ($batch->fresh()->totalJobs === 0) {
            Newsletter::query()->whereKey($newsletterId)->update([
                'status' => NewsletterStatus::Sent->value,
                'sent_at' => now(),
            ]);
        }
    }
}
