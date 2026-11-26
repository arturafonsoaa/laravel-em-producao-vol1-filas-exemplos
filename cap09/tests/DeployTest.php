<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\Probes\ReportForTenant;
use App\Jobs\Probes\Sleeper;
use App\Jobs\SendNewsletter;
use App\Models\NewsletterIssue;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Confere, com Redis real e queue:work em processos à parte, o que o
// capítulo 9 afirma sobre o worker no deploy (Laravel 13.43): SIGTERM
// espera o job atual, Interruptible para no meio, queue:restart passa
// pelo cache, o estado do container vaza entre jobs e o --memory só é
// conferido entre um job e outro.
final class DeployTest extends TestCase
{
    private const DB_FILE = '/tmp/cap09-test.sqlite';

    /** @var list<Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();

        // os workers rodam em outro processo: o banco tem de ser arquivo
        touch(self::DB_FILE);
        config([
            'queue.default' => 'redis',
            'cache.default' => 'redis',
            'database.connections.sqlite.database' => self::DB_FILE,
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
        // a queue fica na database 0 do Redis, e o cache na 1
        Redis::connection()->flushdb();
        Redis::connection('cache')->flushdb();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $worker->stop(0, SIGKILL);
        }

        parent::tearDown();
    }

    /** @param array<string, string> $env */
    private function startWorker(
        array $options = [],
        array $env = [],
    ): Process {
        $worker = new Process(
            [
                'php', 'artisan', 'queue:work', 'redis',
                '--sleep=1', '--timeout=30', ...$options,
            ],
            base_path(),
            $env + [
                'APP_ENV' => 'testing',
                'QUEUE_CONNECTION' => 'redis',
                'CACHE_STORE' => 'redis',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => self::DB_FILE,
                'REDIS_QUEUE_RETRY_AFTER' => '40',
            ],
        );
        $worker->setTimeout(null);
        $worker->start();
        $this->workers[] = $worker;

        return $worker;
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

    private function newsletter(int $subscribers): NewsletterIssue
    {
        foreach (range(1, $subscribers) as $i) {
            Subscriber::create(['email' => "a{$i}@example.com"]);
        }

        return NewsletterIssue::create(['subject' => 'Novembro']);
    }

    private function started(): array
    {
        return Redis::lrange('probe:started', 0, -1);
    }

    private function ran(): array
    {
        return Redis::lrange('probe:ran', 0, -1);
    }

    public function test_sigterm_espera_o_job_atual_terminar(): void
    {
        Sleeper::dispatch(3, 'a');
        $worker = $this->startWorker();
        $this->assertTrue($this->waitUntil(
            fn () => $this->started() === ['a'],
            15,
        ));

        $worker->signal(SIGTERM);
        $signaledAt = microtime(true);
        $this->assertTrue($this->waitUntil(
            fn () => ! $worker->isRunning(),
            10,
        ));

        // o worker terminou o job antes de sair
        $this->assertGreaterThan(2, microtime(true) - $signaledAt);
        $this->assertCount(1, $this->ran());
        $this->assertSame(0, $worker->getExitCode());
        $this->assertStringContainsString(
            'Interrupted',
            $worker->getOutput(),
        );
        $this->assertSame(0, Redis::llen('queues:default'));
    }

    public function test_interruptible_devolve_o_job_e_continua_do_ponto(): void
    {
        $issue = $this->newsletter(10);
        SendNewsletter::dispatch($issue);
        $env = ['CAP09_DELAY_MS' => '500'];

        $first = $this->startWorker([], $env);
        $this->assertTrue($this->waitUntil(
            fn () => DB::table('deliveries')->count() >= 3,
            15,
        ));
        $first->signal(SIGTERM);
        $signaledAt = microtime(true);
        $this->assertTrue($this->waitUntil(
            fn () => ! $first->isRunning(),
            10,
        ));

        // parou no envio seguinte, sem esperar o job inteiro
        $this->assertLessThan(2, microtime(true) - $signaledAt);
        $sentByFirst = DB::table('deliveries')->count();
        $this->assertLessThan(10, $sentByFirst);
        $this->assertSame(
            $sentByFirst,
            (int) $issue->fresh()->last_subscriber_id,
        );
        // o job voltou para a fila, sem esperar o retry_after (o
        // release() o põe na lista de atrasados, com atraso zero)
        $this->assertSame(1, Queue::size('default'));
        $this->assertSame(0, (int) Redis::zcard('queues:default:reserved'));

        $this->startWorker([], $env);
        $this->assertTrue($this->waitUntil(
            fn () => $issue->fresh()->sent_at !== null,
            15,
        ));

        // cada assinante recebeu uma vez, de dois workers diferentes
        $this->assertSame(10, DB::table('deliveries')->count());
        $this->assertSame(10, DB::table('deliveries')
            ->distinct()->count('subscriber_id'));
        $this->assertSame(2, DB::table('deliveries')
            ->distinct()->count('worker_pid'));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_interrupcoes_nao_esgotam_as_tentativas(): void
    {
        $issue = $this->newsletter(10);
        SendNewsletter::dispatch($issue);
        $env = ['CAP09_DELAY_MS' => '300'];

        // o prazo e o teto de exceções vão no payload
        $payload = json_decode(Redis::lindex('queues:default', 0), true);
        $this->assertNotNull($payload['retryUntil']);
        $this->assertSame(3, $payload['maxExceptions']);

        // três deploys durante o envio; o worker roda com --tries=1
        foreach (range(1, 3) as $deploy) {
            $before = DB::table('deliveries')->count();
            $worker = $this->startWorker(['--tries=1'], $env);
            $this->assertTrue($this->waitUntil(
                fn () => DB::table('deliveries')->count() >= $before + 2,
                15,
            ));
            $worker->signal(SIGTERM);
            $this->assertTrue($this->waitUntil(
                fn () => ! $worker->isRunning(),
                10,
            ));
        }

        $this->startWorker(['--tries=1'], $env);
        $this->assertTrue($this->waitUntil(
            fn () => $issue->fresh()->sent_at !== null,
            15,
        ));

        // quatro tentativas, nenhuma falha, um envio por assinante
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(10, DB::table('deliveries')->count());
        $this->assertSame(4, DB::table('deliveries')
            ->distinct()->count('worker_pid'));
    }

    public function test_queue_restart_espera_o_job_atual(): void
    {
        Sleeper::dispatch(3, 'a');
        Sleeper::dispatch(1, 'b');
        $worker = $this->startWorker();
        $this->assertTrue($this->waitUntil(
            fn () => $this->started() === ['a'],
            15,
        ));

        Artisan::call('queue:restart');
        $this->assertTrue($this->waitUntil(
            fn () => ! $worker->isRunning(),
            10,
        ));

        // terminou o "a" e saiu antes do "b"
        $this->assertCount(1, $this->ran());
        $this->assertStringStartsWith('a:', $this->ran()[0]);
        $this->assertSame(1, Redis::llen('queues:default'));
        $this->assertStringContainsString(
            'Received restart signal',
            $worker->getOutput(),
        );
    }

    public function test_queue_restart_nao_chega_ao_worker_com_outro_cache(): void
    {
        Sleeper::dispatch(2, 'a');
        // o worker lê o sinal de um cache que o comando não grava
        $worker = $this->startWorker([], ['CACHE_STORE' => 'array']);
        $this->assertTrue($this->waitUntil(
            fn () => $this->started() === ['a'],
            15,
        ));

        Artisan::call('queue:restart');
        Sleeper::dispatch(1, 'b');
        $this->assertTrue($this->waitUntil(
            fn () => count($this->ran()) === 2,
            15,
        ));
        sleep(2);

        // processou o "b" e continua de pé, com o código de antes
        $this->assertTrue($worker->isRunning());
        $this->assertStringNotContainsString(
            'Received restart signal',
            $worker->getOutput(),
        );
    }

    public function test_singleton_leva_o_tenant_para_o_job_seguinte(): void
    {
        ReportForTenant::dispatch(7);
        ReportForTenant::dispatch(null);

        $worker = $this->startWorker(
            ['--stop-when-empty'],
            ['CAP09_SINGLETON' => '1'],
        );
        $this->assertTrue($this->waitUntil(
            fn () => ! $worker->isRunning(),
            15,
        ));

        $this->assertSame(
            ['7=7', 'sem=7'],
            Redis::lrange('probe:tenant', 0, -1),
        );
    }

    public function test_scoped_zera_o_tenant_entre_jobs(): void
    {
        ReportForTenant::dispatch(7);
        ReportForTenant::dispatch(null);

        $worker = $this->startWorker(['--stop-when-empty']);
        $this->assertTrue($this->waitUntil(
            fn () => ! $worker->isRunning(),
            15,
        ));

        $this->assertSame(
            ['7=7', 'sem=null'],
            Redis::lrange('probe:tenant', 0, -1),
        );
    }

    public function test_memory_so_para_o_worker_entre_jobs(): void
    {
        Sleeper::dispatch(1, 'a');
        Sleeper::dispatch(1, 'b');

        // 1 MB: o worker passa do limite já no primeiro job
        $worker = $this->startWorker(['--memory=1']);
        $this->assertTrue($this->waitUntil(
            fn () => ! $worker->isRunning(),
            15,
        ));

        // o job atual terminou; o worker saiu antes do seguinte
        $this->assertCount(1, $this->ran());
        $this->assertSame(1, Redis::llen('queues:default'));
        $this->assertSame(12, $worker->getExitCode());
        $this->assertStringContainsString(
            'Memory limit exceeded',
            $worker->getOutput(),
        );
    }

    public function test_pending_of_conta_os_payloads_da_classe(): void
    {
        // um payload em failed_jobs, tirado da própria fila
        Sleeper::dispatch(1, 'falhou');
        DB::table('failed_jobs')->insert([
            'uuid' => (string) str()->uuid(),
            'connection' => 'redis',
            'queue' => 'default',
            'payload' => Redis::lpop('queues:default'),
            'exception' => 'Exception',
        ]);
        Sleeper::dispatch(1);
        Sleeper::dispatch(1);
        Sleeper::dispatch(1)->delay(60);
        ReportForTenant::dispatch(1);

        $status = Artisan::call('queue:pending-of', [
            'class' => Sleeper::class,
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $status);
        $this->assertMatchesRegularExpression(
            '/default\s*\|\s*pending\s*\|\s*2/',
            $output,
        );
        $this->assertMatchesRegularExpression(
            '/default\s*\|\s*delayed\s*\|\s*1/',
            $output,
        );
        $this->assertMatchesRegularExpression(
            '/failed_jobs\s*\|\s*1/',
            $output,
        );

        DB::table('failed_jobs')->delete();
        Redis::connection()->flushdb();
        $this->assertSame(0, Artisan::call('queue:pending-of', [
            'class' => Sleeper::class,
        ]));
    }
}
