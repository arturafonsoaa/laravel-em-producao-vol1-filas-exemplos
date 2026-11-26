<?php

declare(strict_types=1);

namespace App\Providers;

use App\Notifications\QueueAlert;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // seção 8.6: o queue:monitor só dispara o evento; quem avisa é
        // este listener
        Event::listen(function (QueueBusy $event) {
            Notification::route('mail', config('services.ops.mail'))
                ->notify(new QueueAlert(
                    "{$event->connectionName}:{$event->queue} cheia",
                    ["{$event->size} jobs na fila."],
                ));
        });
    }
}
