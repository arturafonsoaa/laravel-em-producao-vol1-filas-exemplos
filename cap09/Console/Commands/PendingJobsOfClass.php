<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

// Seção 9.4: quantos payloads de uma classe ainda estão na fila (Redis)
// e em failed_jobs. Antes de apagar ou renomear um job, o número tem de
// ser zero. Lê as listas inteiras: numa fila de milhões de jobs, rode
// fora do horário de pico.
#[Signature('queue:pending-of {class} {--queue=*}')]
#[Description('Conta os payloads de uma classe de job')]
final class PendingJobsOfClass extends Command
{
    public function handle(): int
    {
        $class = ltrim($this->argument('class'), '\\');
        $queues = $this->option('queue') ?: ['default'];
        $redis = Redis::connection(
            config('queue.connections.redis.connection'),
        );
        $rows = [];

        foreach ($queues as $queue) {
            $key = "queues:{$queue}";
            $rows[] = [$queue, 'pending', $this->count(
                $redis->lrange($key, 0, -1),
                $class,
            )];
            $rows[] = [$queue, 'delayed', $this->count(
                $redis->zrange("{$key}:delayed", 0, -1),
                $class,
            )];
            $rows[] = [$queue, 'reserved', $this->count(
                $redis->zrange("{$key}:reserved", 0, -1),
                $class,
            )];
        }

        $rows[] = ['*', 'failed_jobs', $this->count(
            DB::table('failed_jobs')->pluck('payload')->all(),
            $class,
        )];

        $this->table(['queue', 'onde', 'jobs'], $rows);

        return array_sum(array_column($rows, 2)) === 0
            ? self::SUCCESS
            : self::FAILURE;
    }

    /** @param list<string> $payloads */
    private function count(array $payloads, string $class): int
    {
        return count(array_filter(
            $payloads,
            fn (string $payload) => (json_decode($payload, true)
                ['displayName'] ?? null) === $class,
        ));
    }
}
