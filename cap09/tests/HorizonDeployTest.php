<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\Probes\Sleeper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Confere, com o Horizon de verdade (php artisan horizon num processo à
// parte), o que o capítulo 9 afirma sobre o Horizon no deploy: o
// horizon:terminate espera o job atual, e o queue:restart troca os
// workers sem reiniciar o master.
final class HorizonDeployTest extends TestCase
{
    private const DB_FILE = '/tmp/cap09-test.sqlite';

    private ?Process $horizon = null;

    protected function setUp(): void
    {
        parent::setUp();

        touch(self::DB_FILE);
        config([
            'queue.default' => 'redis',
            'cache.default' => 'redis',
            'database.connections.sqlite.database' => self::DB_FILE,
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
        Redis::connection()->flushdb();
        Redis::connection('cache')->flushdb();
    }

    protected function tearDown(): void
    {
        exec('pkill -9 -f "artisan horizon"');
        $this->horizon?->stop(0);

        parent::tearDown();
    }

    private function startHorizon(): void
    {
        $this->horizon = new Process(
            ['php', 'artisan', 'horizon'],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'QUEUE_CONNECTION' => 'redis',
                'CACHE_STORE' => 'redis',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => self::DB_FILE,
                'HORIZON_TIMEOUT' => '30',
                'REDIS_QUEUE_RETRY_AFTER' => '40',
            ],
        );
        $this->horizon->setTimeout(null);
        $this->horizon->start();

        $this->assertTrue($this->waitUntil(
            fn () => count(app(SupervisorRepository::class)->all()) > 0
                && $this->workerPids() !== [],
            30,
        ));
    }

    /** @return list<string> */
    private function workerPids(): array
    {
        // [a]: o padrão não casa com o próprio sh -c do exec()
        exec('pgrep -f "[a]rtisan horizon:work"', $pids);

        return $pids;
    }

    private function waitUntil(callable $condition, int $seconds): bool
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    public function test_horizon_terminate_espera_o_job_atual(): void
    {
        $this->startHorizon();
        Sleeper::dispatch(4, 'a');
        $this->assertTrue($this->waitUntil(
            fn () => Redis::lrange('probe:started', 0, -1) === ['a'],
            15,
        ));

        Artisan::call('horizon:terminate');
        $signaledAt = microtime(true);
        $this->assertTrue($this->waitUntil(
            fn () => ! $this->horizon->isRunning(),
            30,
        ));

        // o Horizon só saiu depois de o job terminar
        $this->assertGreaterThan(3, microtime(true) - $signaledAt);
        $this->assertCount(1, Redis::lrange('probe:ran', 0, -1));
        $this->assertSame([], $this->workerPids());
    }

    public function test_queue_restart_troca_os_workers_e_mantem_o_master(): void
    {
        $this->startHorizon();
        // o worker guarda o valor do sinal quando entra no laço; um
        // job processado garante que ele já está lá
        Sleeper::dispatch(0, 'pronto');
        $this->assertTrue($this->waitUntil(
            fn () => Redis::lrange('probe:ran', 0, -1) !== [],
            15,
        ));
        $before = $this->workerPids();

        Artisan::call('queue:restart');

        // o supervisor do Horizon sobe um worker novo, que lê o código
        // do disco; o master continua o mesmo processo
        $this->assertTrue($this->waitUntil(
            fn () => ($now = $this->workerPids()) !== []
                && array_intersect($now, $before) === [],
            30,
        ));
        $this->assertTrue($this->horizon->isRunning());
    }
}
