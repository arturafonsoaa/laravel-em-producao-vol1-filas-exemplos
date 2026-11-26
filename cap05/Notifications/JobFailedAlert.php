<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

// Sem ShouldQueue de propósito: o alerta de que a queue está falhando
// não pode depender da queue para sair.
final class JobFailedAlert extends Notification
{
    public function __construct(
        public readonly string $job,
        public readonly ?string $uuid,
        public readonly Throwable $exception,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject("[queue] {$this->job} falhou")
            ->line($this->exception::class . ': '
                . $this->exception->getMessage())
            ->line("uuid: {$this->uuid}")
            ->line('Outras falhas da mesma classe nos próximos 10 '
                . 'minutos não geram alerta: confira queue:failed.');
    }
}
