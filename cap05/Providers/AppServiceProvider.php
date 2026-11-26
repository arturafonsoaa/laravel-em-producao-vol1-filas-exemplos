<?php

declare(strict_types=1);

namespace App\Providers;

use App\Notifications\JobFailedAlert;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Throwable;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Queue::failing(function (JobFailed $event): void {
            // se o alerta falhar, o job ainda vai para failed_jobs
            rescue(fn () => $this->alert($event));
        });
    }

    private function alert(JobFailed $event): void
    {
        $job = $event->job->resolveName();
        $key = "failed-alert:{$job}";

        // um alerta por classe a cada 10 minutos
        if (! Cache::add($key, true, 600)) {
            return;
        }

        try {
            Notification::route('mail', config('services.ops.mail'))
                ->notify(new JobFailedAlert(
                    $job,
                    $event->job->uuid(),
                    $event->exception,
                ));
        } catch (Throwable $e) {
            // o alerta não saiu: a próxima falha tenta de novo
            Cache::forget($key);

            throw $e;
        }
    }
}
