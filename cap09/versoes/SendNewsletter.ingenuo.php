<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NewsletterIssue;
use App\Models\Subscriber;
use App\Services\NewsletterMailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

// Versão do início do capítulo 9: envia a newsletter a todos os
// assinantes, um por um. Leva cerca de 20 s com 20 assinantes.
#[Tries(3)]
#[Timeout(30)]
final class SendNewsletter implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly NewsletterIssue $issue,
    ) {}

    public function handle(NewsletterMailer $mailer): void
    {
        Subscriber::query()
            ->orderBy('id')
            ->lazyById(100)
            ->each(fn (Subscriber $subscriber) => $mailer->send(
                $this->issue,
                $subscriber,
            ));

        $this->issue->update(['sent_at' => now()]);
    }
}
