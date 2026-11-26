<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\Subscriber;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

final class SendNewsletterChunk implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Com RateLimited o job é "liberado" e cada release conta como tentativa;
    // por isso o limite é por tempo (retryUntil) e por exceções (maxExceptions), não por $tries.
    public int $tries = 0;

    public int $maxExceptions = 3;

    // ~100 e-mails por job; precisa ficar abaixo do retry_after da fila (90s).
    public int $timeout = 80;

    public bool $deleteWhenMissingModels = true;

    /** @param list<int> $subscriberIds */
    public function __construct(
        public Newsletter $newsletter,
        public array $subscriberIds,
    ) {
        $this->onQueue('newsletter');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new RateLimited('newsletter')];
    }

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $alreadySent = NewsletterDelivery::query()
            ->where('newsletter_id', $this->newsletter->getKey())
            ->whereIn('subscriber_id', $this->subscriberIds)
            ->pluck('subscriber_id')
            ->all();

        $pending = Subscriber::query()
            ->active()
            ->whereIn('id', array_diff($this->subscriberIds, $alreadySent))
            ->get();

        foreach ($pending as $subscriber) {
            Mail::to($subscriber->email)->send(new NewsletterMail($this->newsletter, $subscriber));

            // Registrado logo após cada envio: se o job cair no meio, o retry continua de onde parou.
            NewsletterDelivery::query()->insertOrIgnore([
                'newsletter_id' => $this->newsletter->getKey(),
                'subscriber_id' => $subscriber->getKey(),
                'sent_at' => now(),
            ]);
        }
    }
}
