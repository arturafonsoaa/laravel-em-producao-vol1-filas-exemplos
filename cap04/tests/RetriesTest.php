<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SyncCustomerToCrm;
use App\Models\Customer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\ThrottlesExceptions;
use Illuminate\Queue\Worker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

// Confere, contra um Redis real e um worker de verdade (queue:work),
// o que o capítulo 4 afirma sobre tentativas, prazo, backoff,
// release e timeout no Laravel 13.43. Onde o texto se apoia só no
// código do framework, a prova é este arquivo.
final class RetriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // cache em memória: o rate limiter e o contador do
        // MaxExceptions seguem o relógio do Carbon (travel)
        config([
            'queue.default' => 'redis',
            'queue.connections.redis.retry_after' => 3,
            'cache.default' => 'array',
            'services.crm.url' => 'https://crm.test',
        ]);
        Redis::connection()->flushdb();
        Code::$tries = 2;
        Code::$backoff = [7, 11];
        Code::$backoffCalls = 0;
    }

    private function work(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'redis',
            '--stop-when-empty' => true,
            '--sleep' => 0,
        ]);
    }

    // Roda o worker num processo filho. Um timeout mata o worker
    // (Worker::kill() chama exit), e o filho morre no lugar do
    // PHPUnit. O banco do filho é uma cópia: o resultado volta pelo
    // Redis, que os dois processos compartilham.
    private function workInChild(): void
    {
        $pid = pcntl_fork();

        if ($pid === 0) {
            app('redis')->purge();
            Worker::killUsing(static function (int $status): void {
                Redis::rpush('probe:killed', $status);
                pcntl_exec('/bin/true');
            });
            $this->work();
            pcntl_exec('/bin/true');
        }

        pcntl_waitpid($pid, $status);
        app('redis')->purge();
    }

    private function ran(): array
    {
        return Redis::lrange('probe:ran', 0, -1);
    }

    // segundos até o job atrasado ficar disponível
    private function delay(): int
    {
        $scores = Redis::connection()->command('zrange', [
            'queues:default:delayed', 0, -1, 'WITHSCORES',
        ]);
        $this->assertCount(1, $scores);

        return (int) reset($scores) - Carbon::now()->getTimestamp();
    }

    private function payload(): array
    {
        return json_decode(
            Redis::lindex('queues:default', 0),
            true,
        );
    }

    private function failedException(): string
    {
        $this->assertSame(1, DB::table('failed_jobs')->count());

        return DB::table('failed_jobs')->value('exception');
    }

    // --- 4.1 tentativas e prazo --------------------------------------

    public function test_tries_com_rate_limit_falha_sem_rodar_o_handle(): void
    {
        RateLimiter::for(
            'test',
            fn (object $job): Limit => Limit::perMinute(1),
        );
        dispatch(new LimitedWithTries());

        // o limite está sempre esgotado quando o worker pega o job
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(md5('test'), 60);
            $this->work();
            $this->travel(70)->seconds();
        }

        $this->assertSame([], $this->ran());
        $this->assertStringContainsString(
            'MaxAttemptsExceededException',
            $this->failedException(),
        );
    }

    public function test_release_do_middleware_ignora_o_backoff(): void
    {
        RateLimiter::for(
            'test',
            fn (object $job): Limit => Limit::perMinute(1),
        );
        RateLimiter::hit(md5('test'), 60);
        dispatch(new LimitedWithTries());

        $this->work();

        // #[Backoff(5)] no job; o RateLimited usa o tempo do
        // limitador (60 s) mais 3
        $this->assertEqualsWithDelta(63, $this->delay(), 1);
    }

    public function test_prazo_ignora_tries_e_max_exceptions_ignora_release(): void
    {
        dispatch(new DeadlineWithMaxExceptions());

        // 10 releases e depois só exceção, tudo com atraso 0
        $this->work();

        $this->assertCount(15, $this->ran());
        $exception = $this->failedException();
        $this->assertStringStartsWith('RuntimeException', $exception);
    }

    public function test_retry_for_conta_desde_o_dispatch(): void
    {
        dispatch(new DeadlineReleases());

        $this->assertEqualsWithDelta(
            Carbon::now()->addHour()->getTimestamp(),
            $this->payload()['retryUntil'],
            1,
        );

        $this->work();
        $this->travel(61)->minutes();
        $this->work();

        // o prazo venceu: o job falha antes de rodar o handle()
        $this->assertCount(1, $this->ran());
        $this->assertStringContainsString(
            'MaxAttemptsExceededException',
            $this->failedException(),
        );
    }

    public function test_retry_until_tem_precedencia_sobre_retry_for(): void
    {
        dispatch(new DeadlineBoth());

        $this->assertEqualsWithDelta(
            Carbon::now()->addMinutes(10)->getTimestamp(),
            $this->payload()['retryUntil'],
            1,
        );
    }

    // --- valores gravados no payload ---------------------------------

    public function test_tries_do_dispatch_vale_depois_do_deploy(): void
    {
        Code::$tries = 2;
        dispatch(new TriesFromCode());
        $this->assertSame(2, $this->payload()['maxTries']);

        // o "deploy" muda o código; o job já está na queue
        Code::$tries = 5;
        $this->work();

        $this->assertCount(2, $this->ran());
        $this->assertStringContainsString(
            'MaxAttemptsExceededException',
            $this->failedException(),
        );
    }

    public function test_backoff_roda_uma_vez_no_dispatch(): void
    {
        dispatch(new BackoffFromCode());
        $this->assertSame(1, Code::$backoffCalls);
        $this->assertSame('7,11', $this->payload()['backoff']);

        Code::$backoff = [100, 200];
        $delays = [];

        for ($i = 0; $i < 3; $i++) {
            $this->work();
            $delays[] = $this->delay();
            $this->travel($delays[$i] + 1)->seconds();
        }

        $this->assertSame([7, 11, 11], $delays);
        $this->assertSame(1, Code::$backoffCalls);
    }

    // --- release e backoff -------------------------------------------

    public function test_release_sem_argumento_ignora_o_backoff(): void
    {
        dispatch(new ReleasesPlain());

        // volta na hora: o mesmo worker.run pega de novo
        $this->work();

        $this->assertSame(['1', '2'], $this->ran());
    }

    public function test_release_using_backoff_segue_a_lista(): void
    {
        dispatch(new ReleasesUsingBackoff());
        $delays = [];

        for ($i = 0; $i < 4; $i++) {
            $this->work();
            $delays[] = $this->delay();
            $this->travel($delays[$i] + 1)->seconds();
        }

        $this->assertSame([10, 30, 90, 90], $delays);
    }

    public function test_release_using_backoff_le_o_payload(): void
    {
        dispatch(new ReleasesUsingJitter());
        Code::$backoff = [100, 200];

        $this->work();

        $this->assertSame(7, $this->delay());
    }

    public function test_throttles_exceptions_conta_o_backoff_em_minutos(): void
    {
        dispatch(new Throttled());

        $this->work();

        $this->assertSame(300, $this->delay());
    }

    public function test_throttles_exceptions_esconde_as_excecoes_do_max_exceptions(): void
    {
        dispatch(new ThrottledWithDeadline());

        // backoff 0: cada exceção vira release imediato, até o
        // limitador fechar na 10ª
        $this->work();

        $this->assertCount(10, $this->ran());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertGreaterThan(0, $this->delay());
    }

    // --- erro permanente: falha na hora, com a exceção real ---------

    private function createCustomer(): void
    {
        Schema::create('customers', function ($table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('phone')->nullable();
            $table->timestamps();
        });

        Customer::create(['name' => 'Ana', 'email' => 'a@x.test']);
    }

    public function test_fail_on_exception_falha_na_primeira_tentativa(): void
    {
        $this->createCustomer();
        Http::fake(['*' => Http::response('', 422)]);

        dispatch(new SyncCustomerToCrm(1));
        $this->work();

        Http::assertSentCount(1);
        $exception = $this->failedException();
        $this->assertStringStartsWith(
            'Illuminate\Http\Client\RequestException',
            $exception,
        );
        $this->assertStringContainsString('422', $exception);
        $this->assertSame(0, Queue::size());
    }

    public function test_5xx_volta_com_o_backoff_do_payload(): void
    {
        $this->createCustomer();
        Http::fake(['*' => Http::response('', 503)]);

        dispatch(new SyncCustomerToCrm(1));
        $first = (int) explode(',', $this->payload()['backoff'])[0];
        $this->work();

        Http::assertSentCount(1);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame($first, $this->delay());
        $this->assertGreaterThanOrEqual(10, $first);
        $this->assertLessThanOrEqual(20, $first);
    }

    public function test_dont_retry_falha_na_primeira_tentativa(): void
    {
        app(ExceptionHandler::class)->dontRetry([
            AuthorizationException::class,
        ]);
        dispatch(new ThrowsAuthorization());

        $this->work();

        $this->assertCount(1, $this->ran());
        $this->assertStringStartsWith(
            'Illuminate\Auth\Access\AuthorizationException',
            $this->failedException(),
        );
    }

    public function test_fail_manual_falha_com_a_excecao_passada(): void
    {
        dispatch(new FailsManually());

        $this->work();

        $this->assertCount(1, $this->ran());
        $this->assertStringStartsWith(
            'RuntimeException: 422',
            $this->failedException(),
        );
    }

    // --- timeout -----------------------------------------------------

    public function test_timeout_mata_o_worker_e_o_job_espera_o_retry_after(): void
    {
        Event::listen(JobTimedOut::class, function (): void {
            Redis::rpush('probe:timedout', 1);
        });
        Event::listen(JobFailed::class, function (): void {
            Redis::rpush('probe:failed', 1);
        });
        dispatch(new Slow());

        $this->workInChild();

        $this->assertSame(['1'], Redis::lrange('probe:killed', 0, -1));
        $this->assertCount(1, Redis::lrange('probe:timedout', 0, -1));
        $this->assertSame([], Redis::lrange('probe:failed', 0, -1));
        $this->assertSame([], Redis::lrange('probe:done', 0, -1));

        // o worker não devolveu o job: ele segue reservado
        $this->assertSame(0, Redis::llen('queues:default'));
        $this->assertSame(1, Redis::zcard('queues:default:reserved'));

        // um worker novo não acha nada antes do retry_after (3 s)
        $this->workInChild();
        $this->assertSame(['1'], $this->ran());

        sleep(4);
        $this->workInChild();

        // segunda entrega, com a tentativa anterior gasta
        $this->assertSame(['1', '2'], $this->ran());
    }

    public function test_fail_on_timeout_falha_no_primeiro_timeout(): void
    {
        Event::listen(JobFailed::class, function (JobFailed $e): void {
            Redis::rpush('probe:failed', $e->exception::class);
        });
        dispatch(new SlowFailOnTimeout());

        $this->workInChild();

        $this->assertSame(
            ['Illuminate\Queue\TimeoutExceededException'],
            Redis::lrange('probe:failed', 0, -1),
        );
        $this->assertSame(0, Redis::zcard('queues:default:reserved'));

        sleep(4);
        $this->workInChild();
        $this->assertSame(['1'], $this->ran());
    }
}

// Valores que o "código" devolve; mudar um deles depois do dispatch
// simula um deploy com jobs na queue.
final class Code
{
    public static int $tries = 2;

    public static array $backoff = [7, 11];

    public static int $backoffCalls = 0;
}

#[Tries(3)]
#[Backoff(5)]
final class LimitedWithTries implements ShouldQueue
{
    use Queueable;

    public function middleware(): array
    {
        return [new RateLimited('test')];
    }

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());
    }
}

#[Tries(3)]
#[RetryFor(hours: 2)]
#[MaxExceptions(5)]
final class DeadlineWithMaxExceptions implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());

        if (Redis::incr('probe:n') <= 10) {
            $this->release();

            return;
        }

        throw new RuntimeException('erro de verdade');
    }
}

#[RetryFor(hours: 1)]
final class DeadlineReleases implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());
        $this->release(30);
    }
}

#[RetryFor(hours: 1)]
final class DeadlineBoth implements ShouldQueue
{
    use Queueable;

    public function retryUntil(): Carbon
    {
        return Carbon::now()->addMinutes(10);
    }

    public function handle(): void {}
}

final class TriesFromCode implements ShouldQueue
{
    use Queueable;

    public function tries(): int
    {
        return Code::$tries;
    }

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());
        $this->release();
    }
}

#[Tries(5)]
final class BackoffFromCode implements ShouldQueue
{
    use Queueable;

    public function backoff(): array
    {
        Code::$backoffCalls++;

        return Code::$backoff;
    }

    public function handle(): void
    {
        throw new RuntimeException('falha');
    }
}

#[Tries(5)]
#[Backoff([10, 30, 90])]
final class ReleasesPlain implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());

        if ($this->attempts() === 1) {
            $this->release();
        }
    }
}

#[Tries(10)]
#[Backoff([10, 30, 90])]
final class ReleasesUsingBackoff implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $this->releaseUsingBackoff();
    }
}

#[Tries(5)]
final class ReleasesUsingJitter implements ShouldQueue
{
    use Queueable;

    public function backoff(): array
    {
        return Code::$backoff;
    }

    public function handle(): void
    {
        $this->releaseUsingBackoff();
    }
}

#[Tries(5)]
final class Throttled implements ShouldQueue
{
    use Queueable;

    public function middleware(): array
    {
        return [(new ThrottlesExceptions(10, 600))->backoff(5)];
    }

    public function handle(): void
    {
        throw new RuntimeException('API fora do ar');
    }
}

// #[MaxExceptions(2)] não chega a valer: o middleware captura a
// exceção e devolve o job à fila com release
#[RetryFor(hours: 1)]
#[MaxExceptions(2)]
final class ThrottledWithDeadline implements ShouldQueue
{
    use Queueable;

    public function middleware(): array
    {
        return [new ThrottlesExceptions(10, 600)];
    }

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());

        throw new RuntimeException('API fora do ar');
    }
}

#[Tries(5)]
final class ThrowsAuthorization implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());

        throw new AuthorizationException('sem permissão');
    }
}

#[Tries(5)]
final class FailsManually implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());
        $this->fail(new RuntimeException('422'));
    }
}

#[Tries(3)]
#[Timeout(1)]
final class Slow implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());
        sleep(10);
        Redis::rpush('probe:done', 1);
    }
}

#[Tries(3)]
#[Timeout(1)]
#[FailOnTimeout]
final class SlowFailOnTimeout implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:ran', $this->attempts());
        sleep(10);
    }
}
