<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NewsletterIssue;
use App\Models\Subscriber;
use App\Services\NewsletterMailer;
use Illuminate\Contracts\Queue\Interruptible;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;

// Seção 9.3: a versão que para quando o worker recebe SIGTERM. Ela
// grava até onde chegou depois de cada envio, devolve o job à fila e
// deixa o próximo worker continuar do ponto em que parou. Cada
// devolução conta como tentativa: o limite vai por prazo (capítulo 4).
#[Timeout(30)]
#[RetryFor(hours: 2)]
#[MaxExceptions(3)]
final class SendNewsletter implements ShouldQueue, Interruptible
{
    use Queueable;

    private bool $stopping = false;

    public function __construct(
        public readonly NewsletterIssue $issue,
    ) {}

    public function interrupted(int $signal): void
    {
        $this->stopping = true;
    }

    public function handle(NewsletterMailer $mailer): void
    {
        $lastId = $this->issue->last_subscriber_id ?? 0;
        $subscribers = Subscriber::query()
            ->where('id', '>', $lastId)
            ->orderBy('id')
            ->lazyById(100);

        foreach ($subscribers as $subscriber) {
            if ($this->stopping) {
                // volta para a fila; o próximo worker segue daqui
                $this->release();

                return;
            }

            $mailer->send($this->issue, $subscriber);
            $this->issue->update([
                'last_subscriber_id' => $subscriber->id,
            ]);
        }

        $this->issue->update(['sent_at' => now()]);
    }
}
