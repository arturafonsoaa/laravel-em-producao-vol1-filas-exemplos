<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\QueueHeartbeat;
use App\Notifications\QueueAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

// Seção 8.6. Roda a cada minuto pelo scheduler. Para cada queue de
// config('monitoring.queues'):
//
// - se não há heartbeat esperando, grava a hora e despacha um;
// - se há, mede há quanto tempo a fila espera e alerta acima do limite;
// - se o heartbeat atual espera mais que o triplo do limite, despacha
//   outro.
//
// Duas chaves por queue:
//
// - queue-heartbeat:{queue} guarda a hora do heartbeat atual e decide
//   o redespacho;
// - queue-heartbeat-since:{queue} guarda a hora do primeiro heartbeat
//   que não rodou, e é dela que sai a espera do alerta.
//
// O redespacho cobre o heartbeat que sumiu sem rodar (queue:clear,
// flush do Redis) ou falhou: sem ele, a chave ficaria no cache para
// sempre, nenhum heartbeat novo sairia e o alerta não pararia. Ele
// regrava só a primeira chave, e o alerta continua contando desde o
// primeiro heartbeat. Com os workers parados, entra um heartbeat novo
// a cada três limites, não um por minuto.
final class MonitorQueues extends Command
{
    protected $signature = 'monitor:queues';

    protected $description = 'Alerta quando uma queue não processa '
        . 'o heartbeat a tempo';

    public function handle(): void
    {
        $now = now()->getTimestamp();
        $queues = config('monitoring.queues');

        foreach ($queues as $target => $limit) {
            $key = "queue-heartbeat:{$target}";
            $since = "queue-heartbeat-since:{$target}";

            // add() só grava se a chave não existe
            if (Cache::add($key, $now)) {
                Cache::add($since, $now);
                $this->sendHeartbeat($target, $key, $since);

                continue;
            }

            $sentAt = (int) Cache::get($key, $now);
            $waiting = $now - (int) Cache::get($since, $sentAt);

            if ($waiting > $limit) {
                $this->notifyStalled($target, $waiting);
            }

            // heartbeat perdido ou que falhou: manda outro
            if ($now - $sentAt > 3 * $limit) {
                Cache::put($key, $now);
                $this->sendHeartbeat($target, $key, $since);
            }
        }
    }

    private function sendHeartbeat(
        string $target,
        string $key,
        string $since,
    ): void {
        [$connection, $queue] = explode(':', $target, 2);

        QueueHeartbeat::dispatch($key, $since)
            ->onConnection($connection)
            ->onQueue($queue);
    }

    private function notifyStalled(string $target, int $waiting): void
    {
        // um alerta por queue a cada 10 minutos
        if (! Cache::add("queue-alert:{$target}", true, 600)) {
            return;
        }

        Notification::route('mail', config('services.ops.mail'))
            ->notify(new QueueAlert(
                "{$target} parada",
                ["O heartbeat espera há {$waiting} s."],
            ));
    }
}
