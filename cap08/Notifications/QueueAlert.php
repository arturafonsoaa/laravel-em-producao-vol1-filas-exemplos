<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// Sem ShouldQueue, como o alerta do capítulo 5: o aviso de que a queue
// parou não pode depender da queue para sair.
final class QueueAlert extends Notification
{
    /** @param list<string> $lines */
    public function __construct(
        public readonly string $subject,
        public readonly array $lines = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage())->subject("[queue] {$this->subject}");

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $mail;
    }
}
