<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\IssueInvoice;
use App\Models\Order;
use App\Notifications\JobFailedAlert;
use App\Services\InvoiceApi;
use App\Services\InvoiceRejected;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Throwable;

// Confere, contra um Redis real e um worker de verdade (queue:work),
// o que o capítulo 5 afirma sobre failed(), Queue::failing,
// failed_jobs e queue:retry no Laravel 13.43.
final class FailedJobsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'redis',
            'services.ops.mail' => 'ops@example.com',
        ]);
        Redis::connection()->flushdb();
        // a chave de agrupamento do alerta fica no cache (Redis)
        Cache::flush();
        file_put_contents(storage_path('logs/laravel.log'), '');

        ProbeJob::$failedCalled = false;
        DiscardableProbeJob::$failedCalled = false;
        FailedThrowsProbe::$runs = 0;
        PlainFailingProbe::$runs = 0;
        RetryProbe::$tries = 2;
        RetryProbe::$runs = 0;
        DeadlineProbe::$fail = true;
        DeadlineProbe::$runs = 0;
        DeadlineMethodProbe::$fail = true;
        DeadlineMethodProbe::$runs = 0;
        RenamedProbe::$failedCalled = false;
        CrashProbe::$tries = 1;
        CrashProbe::$crash = 'kill';
        CrashProbe::$failedWith = null;

        // a API rejeita a nota: IssueInvoice falha na primeira
        $this->app->bind(
            InvoiceApi::class,
            fn () => throw new InvoiceRejected('série obrigatória'),
        );
    }

    private function work(string $queue = 'default'): void
    {
        Artisan::call('queue:work', [
            'connection' => 'redis',
            '--queue' => $queue,
            '--stop-when-empty' => true,
        ]);
    }

    private function log(): string
    {
        return file_get_contents(storage_path('logs/laravel.log'));
    }

    private function failedRow(): ?object
    {
        return DB::table('failed_jobs')->first();
    }

    // Roda o worker num processo filho, sem esperar por ele. Dentro do
    // PHPUnit, o Worker::kill() chama exit e derruba o processo, e a
    // imagem não tem posix: o filho termina com pcntl_exec. O SQLite em
    // memória do filho é uma cópia; o que o pai confere vai pelo Redis.
    private function spawnWorker(?callable $before = null): int
    {
        $pid = pcntl_fork();

        if ($pid === 0) {
            $this->purgeRedis();
            Worker::killUsing(static function (): void {
                pcntl_exec('/bin/true');
            });

            try {
                if ($before !== null) {
                    $before();
                }

                $this->work();
            } finally {
                pcntl_exec('/bin/true');
            }
        }

        return $pid;
    }

    private function purgeRedis(): void
    {
        app('redis')->purge('default');
        app('redis')->purge('cache');
    }

    // Eventos de falha gravados no Redis, para valer entre processos.
    private function recordFailureEvents(): void
    {
        Event::listen([
            JobExceptionOccurred::class,
            JobReleasedAfterException::class,
            JobFailed::class,
            JobAttempted::class,
        ], static function (object $event): void {
            Redis::rpush('probe:events', class_basename($event));
        });
    }

    private function events(): array
    {
        return Redis::lrange('probe:events', 0, -1);
    }

    // --- failed() -----------------------------------------------------

    public function test_failed_marca_o_pedido_e_o_job_vai_para_failed_jobs(): void
    {
        Notification::fake();
        $order = Order::create();

        IssueInvoice::dispatch($order);
        $this->work();

        $this->assertSame('failed', $order->fresh()->invoice_status);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        Notification::assertSentOnDemandTimes(JobFailedAlert::class, 1);
    }

    public function test_failed_que_lanca_excecao_ainda_grava_a_falha(): void
    {
        Notification::fake();

        FailedThrowsProbe::dispatch();
        $this->work();

        // o JobFailed roda no finally: registro e alerta saem
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringStartsWith(
            RuntimeException::class . ': api fora',
            $this->failedRow()->exception,
        );
        Notification::assertSentOnDemandTimes(JobFailedAlert::class, 1);

        // ninguém tenta de novo
        $this->assertSame(1, FailedThrowsProbe::$runs);
        $this->assertSame(0, Queue::connection('redis')->size());

        // o log fica com a exceção do failed(), não com a do job
        $this->assertStringContainsString('failed() quebrou', $this->log());
        $this->assertStringNotContainsString('api fora', $this->log());
    }

    public function test_model_apagado_falha_sem_chamar_failed(): void
    {
        Notification::fake();
        $order = Order::create();

        ProbeJob::dispatch($order);
        $order->delete();
        $this->work();

        $exception = DB::table('failed_jobs')->value('exception');
        $this->assertStringStartsWith(
            ModelNotFoundException::class,
            $exception,
        );
        $this->assertFalse(ProbeJob::$failedCalled);
        Notification::assertSentOnDemandTimes(JobFailedAlert::class, 1);
    }

    public function test_delete_when_missing_models_descarta_em_silencio(): void
    {
        Notification::fake();
        $jobFailed = 0;
        Queue::failing(function () use (&$jobFailed): void {
            $jobFailed++;
        });
        $order = Order::create();

        DiscardableProbeJob::dispatch($order);
        $order->delete();
        $this->work();

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, Queue::connection('redis')->size());
        $this->assertFalse(DiscardableProbeJob::$failedCalled);
        $this->assertSame(0, $jobFailed);
        Notification::assertNothingSent();
    }

    // --- worker que morre ---------------------------------------------

    public function test_sigkill_nao_dispara_evento_e_o_job_volta_depois_do_retry_after(): void
    {
        config(['queue.connections.redis.retry_after' => 5]);
        CrashProbe::$tries = 2;
        $this->recordFailureEvents();

        CrashProbe::dispatch();
        $pid = $this->spawnWorker();
        pcntl_waitpid($pid, $status);
        $this->purgeRedis();

        $this->assertTrue(pcntl_wifsignaled($status));
        $this->assertSame(SIGKILL, pcntl_wtermsig($status));
        $this->assertCount(1, Redis::lrange('probe:ran', 0, -1));
        $this->assertSame([], $this->events());

        // antes do retry_after, o job não está disponível
        $this->work();
        $this->assertCount(1, Redis::lrange('probe:ran', 0, -1));

        // depois dele, roda de novo, em silêncio
        sleep(6);
        $this->work();

        $this->assertCount(2, Redis::lrange('probe:ran', 0, -1));
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertNotContains('JobFailed', $this->events());
    }

    public function test_sigkill_sem_tentativas_falha_com_max_attempts(): void
    {
        config(['queue.connections.redis.retry_after' => 1]);
        $this->recordFailureEvents();

        CrashProbe::dispatch();
        pcntl_waitpid($this->spawnWorker(), $status);
        $this->purgeRedis();
        $this->assertSame([], $this->events());

        sleep(2);
        $this->work();

        // o handle() não roda de novo, e a causa real não aparece
        $this->assertCount(1, Redis::lrange('probe:ran', 0, -1));
        $this->assertStringStartsWith(
            MaxAttemptsExceededException::class,
            $this->failedRow()->exception,
        );
        $this->assertSame(
            MaxAttemptsExceededException::class,
            CrashProbe::$failedWith,
        );
    }

    public function test_falta_de_memoria_so_vai_para_o_log(): void
    {
        config(['queue.connections.redis.retry_after' => 1]);
        CrashProbe::$crash = 'oom';
        $this->recordFailureEvents();

        CrashProbe::dispatch();
        $pid = $this->spawnWorker(static function (): void {
            // a saída do erro fatal no filho não suja a do PHPUnit (o
            // log ganha um erro de StreamOutput, efeito deste fclose)
            fclose(STDOUT);
            fclose(STDERR);
            fopen('/dev/null', 'w');
            fopen('/dev/null', 'w');
            ini_set(
                'memory_limit',
                (string) (memory_get_usage(true) + 32 * 1024 * 1024),
            );
        });
        pcntl_waitpid($pid, $status);
        $this->purgeRedis();

        // o processo morreu com o erro fatal, e só o log viu
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertNotSame(0, pcntl_wexitstatus($status));
        $this->assertSame([], $this->events());
        $this->assertStringContainsString(
            'Allowed memory size',
            $this->log(),
        );

        sleep(2);
        $this->work();

        $this->assertStringStartsWith(
            MaxAttemptsExceededException::class,
            $this->failedRow()->exception,
        );
    }

    // --- Queue::failing -----------------------------------------------

    public function test_listener_de_falha_que_lanca_excecao_perde_o_job(): void
    {
        Notification::fake();
        // o listener ingênuo: sem rescue(), e o serviço de alerta fora
        Queue::failing(function (): void {
            throw new RuntimeException('serviço de alerta fora');
        });

        IssueInvoice::dispatch(Order::create());
        $this->work();

        // o job não está em failed_jobs nem voltou para a fila
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, Queue::connection('redis')->size());

        // e o log só tem a exceção do alerta
        $this->assertStringContainsString(
            'serviço de alerta fora',
            $this->log(),
        );
        $this->assertStringNotContainsString(
            'série obrigatória',
            $this->log(),
        );
    }

    public function test_listener_que_lanca_perde_o_job_que_esgotou_as_tentativas(): void
    {
        Queue::failing(function (): void {
            throw new RuntimeException('serviço de alerta fora');
        });

        PlainFailingProbe::dispatch();
        $this->work();

        $this->assertSame(2, PlainFailingProbe::$runs);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, Queue::connection('redis')->size());

        // a primeira tentativa vai para o log; a última, não
        $this->assertStringContainsString('api fora 1', $this->log());
        $this->assertStringNotContainsString('api fora 2', $this->log());
        $this->assertStringContainsString(
            'serviço de alerta fora',
            $this->log(),
        );
    }

    public function test_alerta_que_falha_dentro_do_rescue_nao_perde_o_job(): void
    {
        // e-mail fora: o envio do alerta lança exceção
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.invalid',
            'mail.mailers.smtp.port' => 25,
        ]);

        IssueInvoice::dispatch(Order::create());
        $this->work();

        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_alerta_que_falha_nao_cala_a_falha_seguinte(): void
    {
        // e-mail fora: o primeiro alerta não sai
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.invalid',
            'mail.mailers.smtp.port' => 25,
        ]);

        IssueInvoice::dispatch(Order::create());
        $this->work();

        // o e-mail volta; a falha seguinte da mesma classe alerta,
        // dentro dos 10 minutos do agrupamento
        Notification::fake();

        IssueInvoice::dispatch(Order::create());
        $this->work();

        $this->assertSame(2, DB::table('failed_jobs')->count());
        Notification::assertSentOnDemandTimes(JobFailedAlert::class, 1);
    }

    public function test_um_alerta_por_classe_a_cada_dez_minutos(): void
    {
        Notification::fake();

        foreach (range(1, 3) as $i) {
            IssueInvoice::dispatch(Order::create());
        }
        $this->work();

        $this->assertSame(3, DB::table('failed_jobs')->count());
        Notification::assertSentOnDemandTimes(JobFailedAlert::class, 1);
    }

    public function test_quatro_workers_falhando_juntos_mandam_um_alerta(): void
    {
        $this->assertSame('redis', config('cache.default'));
        Event::listen(NotificationSent::class, static function (): void {
            Redis::incr('probe:alerts');
        });
        Event::listen(JobFailed::class, static function (): void {
            Redis::incr('probe:failed');
        });

        foreach (range(1, 4) as $i) {
            BarrierProbe::dispatch();
        }

        // cada worker pega um job; os quatro esperam uns pelos outros
        // e falham juntos
        $pids = array_map(fn () => $this->spawnWorker(), range(1, 4));
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $this->purgeRedis();

        $this->assertSame('4', Redis::get('probe:started'));
        $this->assertSame('4', Redis::get('probe:failed'));
        $this->assertSame('1', Redis::get('probe:alerts'));
    }

    // --- a consulta em failed_jobs ------------------------------------

    public static function databases(): array
    {
        return [
            'MySQL' => ['mysql', [
                'host' => 'mysql',
                'port' => 3306,
                'username' => 'root',
            ], <<<'SQL'
                select payload->>'$.displayName' as job,
                       substring_index(exception, '\n', 1) as erro,
                       count(*) as total
                from failed_jobs
                group by job, erro
                order by total desc;
                SQL],
            'PostgreSQL' => ['pgsql', [
                'host' => 'postgres',
                'port' => 5432,
                'username' => 'postgres',
            ], <<<'SQL'
                select payload::json->>'displayName' as job,
                       split_part(exception, E'\n', 1) as erro,
                       count(*) as total
                from failed_jobs
                group by job, erro
                order by total desc;
                SQL],
        ];
    }

    #[DataProvider('databases')]
    public function test_consulta_agrupa_as_falhas_por_classe_e_erro(
        string $connection,
        array $settings,
        string $sql,
    ): void {
        Notification::fake();
        config([
            "database.connections.{$connection}" => [
                ...config("database.connections.{$connection}"),
                ...$settings,
                'database' => 'laravel',
                'password' => 'secret',
            ],
            'queue.failed.database' => $connection,
        ]);
        Artisan::call('migrate:fresh', [
            '--database' => $connection,
            '--force' => true,
        ]);

        foreach (range(1, 3) as $i) {
            IssueInvoice::dispatch(Order::create());
        }
        PlainFailingProbe::dispatch();
        $this->work();

        $rows = DB::connection($connection)->select($sql);

        $this->assertCount(2, $rows);
        $this->assertSame(IssueInvoice::class, $rows[0]->job);
        $this->assertSame(3, (int) $rows[0]->total);
        $this->assertStringStartsWith(
            InvoiceRejected::class . ': série obrigatória in ',
            $rows[0]->erro,
        );
        $this->assertStringNotContainsString("\n", $rows[0]->erro);
        $this->assertSame(PlainFailingProbe::class, $rows[1]->job);
        $this->assertSame(1, (int) $rows[1]->total);
    }

    // --- queue:retry --------------------------------------------------

    public function test_retry_reprocessa_e_tira_de_failed_jobs(): void
    {
        Notification::fake();
        $order = Order::create();

        IssueInvoice::dispatch($order);
        $this->work();
        $uuid = DB::table('failed_jobs')->value('uuid');

        // o deploy corrige a API, e o job é reprocessado pelo uuid
        $this->app->bind(InvoiceApi::class, InvoiceApi::class);
        Artisan::call('queue:retry', ['id' => [$uuid]]);

        // o registro sai antes de o job rodar
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(1, Queue::connection('redis')->size());

        $this->work();

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame('issued', $order->fresh()->invoice_status);
        $this->assertSame('NF-1-' . $order->id, $order->fresh()->invoice_number);
    }

    public function test_retry_zera_as_tentativas_e_mantem_o_payload_original(): void
    {
        RetryProbe::dispatch()->onQueue('invoices');
        $this->work('invoices');
        $this->assertSame(2, RetryProbe::$runs);
        $failed = json_decode($this->failedRow()->payload, true);

        // o "deploy" muda as tentativas; o job já está em failed_jobs
        RetryProbe::$tries = 5;
        Artisan::call('queue:retry', ['id' => ['all']]);

        // volta para a queue de origem, com o payload gravado
        $pushed = json_decode(Redis::lindex('queues:invoices', 0), true);
        $this->assertSame(0, $pushed['attempts']);
        $this->assertSame(
            Arr::except($failed, 'attempts'),
            Arr::except($pushed, 'attempts'),
        );
        $this->assertSame(2, $pushed['maxTries']);
        $this->assertSame(30, $pushed['timeout']);

        $this->work('invoices');

        // mais duas tentativas, e não cinco
        $this->assertSame(4, RetryProbe::$runs);
    }

    public function test_falha_depois_do_retry_troca_a_excecao_e_mantem_o_uuid(): void
    {
        RetryProbe::dispatch();
        $this->work();
        $before = $this->failedRow();
        $this->assertStringContainsString('tentativa 2', $before->exception);

        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->work();

        $after = $this->failedRow();
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame($before->uuid, $after->uuid);
        $this->assertNotEquals($before->id, $after->id);
        $this->assertStringContainsString('tentativa 4', $after->exception);
        $this->assertStringNotContainsString(
            'tentativa 2',
            $after->exception,
        );
    }

    public static function deadlineJobs(): array
    {
        return [
            '#[RetryFor]' => [DeadlineProbe::class],
            'retryUntil()' => [DeadlineMethodProbe::class],
        ];
    }

    /** @param class-string<DeadlineProbe|DeadlineMethodProbe> $class */
    #[DataProvider('deadlineJobs')]
    public function test_retry_recalcula_o_prazo(string $class): void
    {
        $this->freezeTime();
        $class::dispatch();
        $this->work();
        $deadline = json_decode($this->failedRow()->payload, true)['retryUntil'];
        $this->assertSame(now()->addSeconds(60)->getTimestamp(), $deadline);

        // o prazo vence antes do retry
        $this->travel(120)->seconds();
        $class::$fail = false;
        Artisan::call('queue:retry', ['id' => ['all']]);

        $pushed = json_decode(Redis::lindex('queues:default', 0), true);
        $this->assertSame(
            now()->addSeconds(60)->getTimestamp(),
            $pushed['retryUntil'],
        );

        $this->work();

        // o handle() roda, em vez de falhar por prazo vencido
        $this->assertSame(2, $class::$runs);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    // --- classe renomeada ---------------------------------------------

    public function test_classe_renomeada_gasta_as_tentativas_sem_chamar_failed(): void
    {
        Notification::fake();
        $attempts = [];
        Event::listen(
            JobExceptionOccurred::class,
            function (JobExceptionOccurred $event) use (&$attempts): void {
                $attempts[] = $event->exception::class . ': '
                    . $event->exception->getMessage();
            },
        );

        // o "deploy" renomeia a classe; o payload aponta para o nome
        // antigo, que não existe mais (mesmo tamanho, para o serialize)
        RenamedProbe::dispatch();
        $payload = Redis::lpop('queues:default');
        Queue::connection('redis')->pushRaw(
            str_replace('RenamedProbe', 'RenamedGhost', $payload),
        );
        $this->work();

        // cada tentativa falha antes de chegar ao handle(), com
        // "tried to access a property on an incomplete object"
        $this->assertCount(3, $attempts, implode("\n", $attempts));
        foreach ($attempts as $attempt) {
            $this->assertStringContainsString('incomplete object', $attempt);
        }
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString(
            'Tests\Feature\RenamedGhost',
            strtok($this->failedRow()->exception, "\n"),
        );
        $this->assertFalse(RenamedProbe::$failedCalled);
        Notification::assertSentOnDemandTimes(JobFailedAlert::class, 1);
    }
}

final class ProbeJob implements ShouldQueue
{
    use Queueable;

    public static bool $failedCalled = false;

    public function __construct(public readonly Order $order) {}

    public function handle(): void {}

    public function failed(?Throwable $e): void
    {
        self::$failedCalled = true;
    }
}

#[DeleteWhenMissingModels]
final class DiscardableProbeJob implements ShouldQueue
{
    use Queueable;

    public static bool $failedCalled = false;

    public function __construct(public readonly Order $order) {}

    public function handle(): void {}

    public function failed(?Throwable $e): void
    {
        self::$failedCalled = true;
    }
}

#[Tries(1)]
final class FailedThrowsProbe implements ShouldQueue
{
    use Queueable;

    public static int $runs = 0;

    public function handle(): void
    {
        self::$runs++;

        throw new RuntimeException('api fora');
    }

    public function failed(?Throwable $e): void
    {
        throw new LogicException('failed() quebrou');
    }
}

#[Tries(2)]
final class PlainFailingProbe implements ShouldQueue
{
    use Queueable;

    public static int $runs = 0;

    public function handle(): void
    {
        self::$runs++;

        throw new RuntimeException('api fora ' . self::$runs);
    }
}

// As tentativas vêm de uma estática, para o teste simular um deploy
// que muda o valor depois da falha.
#[Timeout(30)]
final class RetryProbe implements ShouldQueue
{
    use Queueable;

    public static int $tries = 2;

    public static int $runs = 0;

    public function tries(): int
    {
        return self::$tries;
    }

    public function handle(): void
    {
        self::$runs++;

        throw new RuntimeException('tentativa ' . self::$runs);
    }
}

#[RetryFor(seconds: 60)]
final class DeadlineProbe implements ShouldQueue
{
    use Queueable;

    public static bool $fail = true;

    public static int $runs = 0;

    public function handle(): void
    {
        self::$runs++;

        if (self::$fail) {
            $this->fail(new RuntimeException('api fora'));
        }
    }
}

final class DeadlineMethodProbe implements ShouldQueue
{
    use Queueable;

    public static bool $fail = true;

    public static int $runs = 0;

    public function retryUntil(): Carbon
    {
        return now()->addSeconds(60);
    }

    public function handle(): void
    {
        self::$runs++;

        if (self::$fail) {
            $this->fail(new RuntimeException('api fora'));
        }
    }
}

#[Tries(3)]
final class RenamedProbe implements ShouldQueue
{
    use Queueable;

    public static bool $failedCalled = false;

    public function handle(): void {}

    public function failed(?Throwable $e): void
    {
        self::$failedCalled = true;
    }
}

// Morre no meio da primeira tentativa: SIGKILL ou falta de memória.
final class CrashProbe implements ShouldQueue
{
    use Queueable;

    public static int $tries = 1;

    public static string $crash = 'kill';

    public static ?string $failedWith = null;

    public function tries(): int
    {
        return self::$tries;
    }

    public function handle(): void
    {
        Redis::rpush('probe:ran', getmypid());

        if (Redis::llen('probe:ran') > 1) {
            return;
        }

        if (self::$crash === 'kill') {
            exec('kill -9 ' . getmypid());
        }

        $memory = str_repeat('x', 256 * 1024 * 1024);
    }

    public function failed(?Throwable $e): void
    {
        self::$failedWith = $e::class;
    }
}

// Cada um espera os quatro começarem e então falha: as falhas
// chegam juntas ao listener do alerta.
#[Tries(1)]
final class BarrierProbe implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::incr('probe:started');
        $limit = microtime(true) + 5;

        while (
            (int) Redis::get('probe:started') < 4
            && microtime(true) < $limit
        ) {
            usleep(1000);
        }

        throw new RuntimeException('api fora');
    }
}
