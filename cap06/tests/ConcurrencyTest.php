<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\IssueInvoice;
use App\Models\Order;
use App\Services\InvoiceApi;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;

// Confere, contra um Redis real e um worker de verdade (queue:work),
// o que o capítulo 6 afirma sobre WithoutOverlapping, cache locks e
// unique jobs no Laravel 13.43.
final class ConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'redis',
            'cache.default' => 'redis',
            'services.invoice_api.delay' => 0,
        ]);
        Redis::connection()->flushdb();
        Cache::flush();
        UniqueProbe::$fail = false;
        UniqueProbe::$lockFreeDuringHandle = null;
        UntilProcessingProbe::$lockFreeDuringHandle = null;
    }

    protected function tearDown(): void
    {
        Worker::killUsing(null);

        parent::tearDown();
    }

    private function work(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'redis',
            '--stop-when-empty' => true,
        ]);
    }

    // Roda o worker num processo filho. Um timeout mata o worker
    // (Worker::kill() chama exit), e o filho morre no lugar do PHPUnit.
    // O banco do filho é uma cópia: o resultado volta pelo Redis.
    private function workInChild(): void
    {
        $pid = pcntl_fork();

        if ($pid === 0) {
            $this->purgeRedis();
            Worker::killUsing(static function (int $status): void {
                Redis::set('probe:killed', $status);
                // morre sem passar por finally, como no SIGKILL
                pcntl_exec('/bin/true');
            });
            $this->work();
            pcntl_exec('/bin/true');
        }

        pcntl_waitpid($pid, $status);
        $this->purgeRedis();
    }

    // conexões novas, para pai e filho não dividirem o socket
    private function purgeRedis(): void
    {
        app('redis')->purge('default');
        app('redis')->purge('cache');
    }

    // TTL da chave do lock no Redis do cache (-2: não existe)
    private function lockTtl(string $key): int
    {
        return (int) Cache::store()->lockConnection()
            ->ttl(Cache::getPrefix().$key);
    }

    private function queued(): int
    {
        return Queue::connection('redis')->size('default');
    }

    public function test_o_pedido_e_lido_antes_do_lock_e_o_handle_rele(): void
    {
        $order = Order::create();

        // o worker desserializa o job (e lê o pedido) antes do
        // middleware; o outro job termina nesse intervalo
        $job = unserialize(serialize(new IssueInvoice($order)));
        $order->update(['invoice_status' => 'issued']);

        $this->assertSame('pending', $job->order->invoice_status);

        $job->handle(new InvoiceApi());

        // com o refresh() no handle(), a guarda vê o pedido emitido
        $this->assertSame(0, InvoiceApi::issuedFor($order));
    }

    public function test_dois_jobs_do_mesmo_pedido_emitem_uma_nota(): void
    {
        $order = Order::create();

        IssueInvoice::dispatch($order);
        IssueInvoice::dispatch($order);

        // simula o primeiro job no meio da emissão: o lock é dele
        $key = (new WithoutOverlapping($order->id))
            ->getLockKey(new IssueInvoice($order));
        $lock = Cache::lock($key, 60);
        $this->assertTrue($lock->get());

        // os dois voltam para a fila sem chamar a API
        $this->work();
        $this->assertSame(0, InvoiceApi::issuedFor($order));
        $this->assertSame(2, $this->queued());

        $lock->release();
    }

    public function test_o_model_e_lido_antes_dos_middlewares(): void
    {
        $order = Order::create();
        ReadOrderProbe::dispatch($order);

        // um middleware grava a nota antes do handle(), como o job
        // que termina enquanto o outro espera o lock
        $this->work();

        $this->assertSame('pending', Redis::get('probe:seen'));
        $this->assertSame('issued', Redis::get('probe:refreshed'));
    }

    public function test_o_lock_e_por_pedido_e_sem_chave_e_da_classe(): void
    {
        $order42 = Order::create();
        $order43 = Order::create();

        // o primeiro job do pedido 42 está com o lock
        $key = (new WithoutOverlapping($order42->id))
            ->getLockKey(new IssueInvoice($order42));
        Cache::lock($key)->get();

        // o do pedido 43 roda sem esperar
        IssueInvoice::dispatch($order43);
        $this->work();
        $this->assertSame(1, InvoiceApi::issuedFor($order43));

        // sem chave, o lock do pedido 42 segura o do 43
        $key = (new WithoutOverlapping())
            ->getLockKey(new KeylessProbe($order42->id));
        $this->assertSame(
            'laravel-queue-overlap:'.KeylessProbe::class.':',
            $key,
        );
        Cache::lock($key)->get();

        KeylessProbe::dispatch($order43->id);
        $this->work();
        $this->assertNull(Redis::get('probe:keyless'));
        $this->assertSame(1, $this->queued());
    }

    public function test_com_retry_for_o_lock_ocupado_so_falha_no_prazo(): void
    {
        $order = Order::create();
        $key = (new WithoutOverlapping($order->id))
            ->getLockKey(new IssueInvoice($order));
        Cache::lock($key)->get();

        IssueInvoice::dispatch($order);

        // cinco voltas: mais que o MaxExceptions(3), e o job continua
        // na fila; cada volta espera os 10 s do releaseAfter
        for ($i = 0; $i < 5; $i++) {
            $this->work();
            $this->travel(11)->seconds();
        }

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(1, $this->queued());
        $this->assertSame(0, InvoiceApi::issuedFor($order));

        // passado o prazo do RetryFor(minutes: 10), falha
        $this->travel(10)->minutes();
        $this->work();

        $failed = DB::table('failed_jobs')->first();
        $this->assertNotNull($failed);
        $this->assertStringContainsString(
            'MaxAttemptsExceededException',
            $failed->exception,
        );
        // as cinco voltas pelo lock contaram como tentativa (o
        // payload gravado é o de antes da reserva que falhou)
        $this->assertSame(
            5,
            json_decode($failed->payload)->attempts,
        );
        $this->assertSame(0, InvoiceApi::issuedFor($order));
    }

    public function test_excecao_no_job_libera_o_lock(): void
    {
        OverlapProbe::dispatch();
        $this->work();

        $this->assertSame(1, DB::table('failed_jobs')->count());
        $key = (new WithoutOverlapping('k'))
            ->getLockKey(new OverlapProbe());
        $this->assertTrue(Cache::lock($key, 10)->get());
    }

    public function test_timeout_deixa_o_lock_do_overlap_preso(): void
    {
        // sem expireAfter: o lock fica sem prazo
        TimeoutProbe::dispatch(false);
        $this->workInChild();

        $this->assertSame(
            (string) Worker::EXIT_ERROR,
            Redis::get('probe:killed'),
        );
        $key = (new WithoutOverlapping('t'))
            ->getLockKey(new TimeoutProbe(false));
        $this->assertSame(-1, $this->lockTtl($key));
        $this->assertFalse(Cache::lock($key, 10)->get());

        // com expireAfter(60): o lock fica, mas com prazo
        Cache::lock($key)->forceRelease();
        Redis::del('probe:killed');
        TimeoutProbe::dispatch(true);
        $this->workInChild();

        $this->assertSame(
            (string) Worker::EXIT_ERROR,
            Redis::get('probe:killed'),
        );
        $ttl = $this->lockTtl($key);
        $this->assertGreaterThan(50, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);
    }

    public function test_force_release_solta_o_lock_preso(): void
    {
        $order = Order::create();
        $key = (new WithoutOverlapping($order->id))
            ->getLockKey(new IssueInvoice($order));

        // lock deixado por um worker morto: sem prazo, dono perdido
        Cache::lock($key)->get();
        $this->assertFalse(Cache::lock($key, 10)->get());
        // release() de quem não é o dono não solta
        Cache::lock($key)->release();
        $this->assertFalse(Cache::lock($key, 10)->get());

        Cache::lock($key)->forceRelease();
        $this->assertTrue(Cache::lock($key, 10)->get());
    }

    public function test_block_espera_e_desiste_com_excecao(): void
    {
        // outro processo (o controller, por exemplo) segura o lock
        Cache::lock('invoice:order:1', 60)->get();
        $ran = false;

        try {
            Cache::lock('invoice:order:1', 60)
                ->block(1, function () use (&$ran): void {
                    $ran = true;
                });
            $this->fail('block() devia lançar LockTimeoutException');
        } catch (LockTimeoutException) {
            $this->assertFalse($ran);
        }

        // block() com closure libera o lock no fim
        Cache::lock('invoice:order:1')->forceRelease();
        Cache::lock('invoice:order:1', 60)->block(1, fn () => null);
        $this->assertTrue(Cache::lock('invoice:order:1', 60)->get());
    }

    public function test_unique_descarta_o_segundo_dispatch(): void
    {
        UniqueProbe::dispatch();
        UniqueProbe::dispatch();

        $this->assertSame(1, $this->queued());
    }

    public function test_queue_clear_deixa_o_lock_unique_preso(): void
    {
        UniqueProbe::dispatch();
        Artisan::call('queue:clear', [
            'connection' => 'redis',
            '--force' => true,
        ]);
        $this->assertSame(0, $this->queued());

        // a fila está vazia, e o dispatch é descartado em silêncio
        UniqueProbe::dispatch();
        $this->assertSame(0, $this->queued());

        Cache::lock(UniqueLock::getKey(new UniqueProbe()))
            ->forceRelease();
        UniqueProbe::dispatch();
        $this->assertSame(1, $this->queued());
    }

    public function test_bus_dispatch_e_chain_nao_checam_unique(): void
    {
        UniqueProbe::dispatch();
        Bus::dispatch(new UniqueProbe());
        Bus::chain([new UniqueProbe()])->dispatch();

        $this->assertSame(3, $this->queued());
    }

    public function test_queue_retry_nao_checa_unique(): void
    {
        UniqueProbe::$fail = true;
        UniqueProbe::dispatch();
        $this->work();
        $this->assertSame(1, DB::table('failed_jobs')->count());

        // a falha liberou o lock; um dispatch novo o pega
        UniqueProbe::dispatch();
        Artisan::call('queue:retry', ['id' => ['all']]);

        $this->assertSame(2, $this->queued());
    }

    public function test_unique_segura_o_lock_durante_o_handle(): void
    {
        UniqueProbe::dispatch();
        $this->work();

        $this->assertFalse(UniqueProbe::$lockFreeDuringHandle);
    }

    public function test_until_processing_libera_o_lock_ao_comecar(): void
    {
        UntilProcessingProbe::dispatch();
        $this->work();

        $this->assertTrue(UntilProcessingProbe::$lockFreeDuringHandle);
    }

    public function test_model_apagado_libera_o_lock_unique(): void
    {
        foreach ([UniqueModelProbe::class, UniqueMissingProbe::class]
            as $class) {
            $order = Order::create();
            $class::dispatch($order);
            $this->assertSame(1, $this->queued());

            $order->delete();
            $this->work();

            // o job saiu da fila sem rodar (falhou ou foi apagado), e o
            // lock saiu com ele: o dispatch seguinte entra na fila
            $this->assertSame(0, $this->queued());
            $this->assertNull(Redis::get('probe:unique-model'));
            $class::dispatch($order);
            $this->assertSame(1, $this->queued(), $class);

            Queue::connection('redis')->clear('default');
        }

        // sem DeleteWhenMissingModels, falha; com ele, é apagado
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_worker_morto_nao_prende_o_lock_unique(): void
    {
        $retryAfter = config('queue.connections.redis.retry_after');

        // Tries(2): roda de novo e termina
        // Tries(1): falha de vez na volta, sem rodar
        foreach ([
            DyingUniqueProbe::class => ['1', 0],
            DyingUniqueOnceProbe::class => [null, 1],
        ] as $class => [$finished, $failed]) {
            Redis::del('probe:runs', 'probe:finished');
            DB::table('failed_jobs')->delete();
            $class::dispatch();

            // o worker morre no meio do handle(), sem finally
            $this->workInChild();
            $this->assertSame('1', Redis::get('probe:runs'));

            // o lock continua: o dispatch novo é descartado
            $class::dispatch();
            $this->assertSame(1, $this->queued());

            // o job volta depois do retry_after
            $this->travel($retryAfter + 1)->seconds();
            $this->work();

            $this->assertSame(0, $this->queued());
            $this->assertSame($finished, Redis::get('probe:finished'));
            $this->assertSame(
                $failed,
                DB::table('failed_jobs')->count(),
            );

            // nos dois casos, o lock saiu
            $this->assertTrue(
                Cache::lock(UniqueLock::getKey(new $class()), 10)
                    ->get(),
                $class,
            );
            Cache::lock(UniqueLock::getKey(new $class()))
                ->forceRelease();
        }
    }

    public function test_lock_do_driver_null_sempre_e_concedido(): void
    {
        $null = Cache::build(['driver' => 'null']);

        $this->assertTrue($null->lock('pedido:1', 60)->get());
        $this->assertTrue($null->lock('pedido:1', 60)->get());
    }

    public function test_lock_do_driver_array_vale_so_no_processo(): void
    {
        // cada worker é um processo, com o próprio store array
        $worker1 = Cache::build(['driver' => 'array']);
        $worker2 = Cache::build(['driver' => 'array']);

        $this->assertTrue($worker1->lock('pedido:1', 60)->get());
        $this->assertFalse($worker1->lock('pedido:1', 60)->get());
        $this->assertTrue($worker2->lock('pedido:1', 60)->get());
    }
}

final class OverlapProbe implements ShouldQueue
{
    use Queueable;

    public function middleware(): array
    {
        return [new WithoutOverlapping('k')];
    }

    public function handle(): void
    {
        throw new RuntimeException('falhou');
    }
}

final class UniqueProbe implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public static bool $fail = false;

    public static ?bool $lockFreeDuringHandle = null;

    public function uniqueId(): string
    {
        return 'pedido-1';
    }

    public function handle(): void
    {
        if (self::$fail) {
            throw new RuntimeException('falhou');
        }

        $lock = Cache::lock(UniqueLock::getKey($this), 10);
        self::$lockFreeDuringHandle = $lock->get();
        $lock->release();
    }
}

final class UntilProcessingProbe implements
    ShouldQueue,
    ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public static ?bool $lockFreeDuringHandle = null;

    public function uniqueId(): string
    {
        return 'pedido-1';
    }

    public function handle(): void
    {
        $lock = Cache::lock(UniqueLock::getKey($this), 10);
        self::$lockFreeDuringHandle = $lock->get();
        $lock->release();
    }
}

// Registra o que o handle() viu antes e depois do refresh(). O
// middleware grava a nota antes do handle().
final class ReadOrderProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function middleware(): array
    {
        return [
            function (object $job, callable $next): mixed {
                Order::whereKey($job->order->id)
                    ->update(['invoice_status' => 'issued']);

                return $next($job);
            },
        ];
    }

    public function handle(): void
    {
        Redis::set('probe:seen', $this->order->invoice_status);
        $this->order->refresh();
        Redis::set('probe:refreshed', $this->order->invoice_status);
    }
}

// WithoutOverlapping sem chave: um lock para a classe toda.
final class KeylessProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $orderId,
    ) {}

    public function middleware(): array
    {
        return [new WithoutOverlapping()->releaseAfter(10)];
    }

    public function handle(): void
    {
        Redis::set('probe:keyless', $this->orderId);
    }
}

// Estoura o Timeout(1) com o lock do WithoutOverlapping na mão.
#[Timeout(1)]
final class TimeoutProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly bool $expire,
    ) {}

    public function middleware(): array
    {
        $overlap = new WithoutOverlapping('t');

        return [$this->expire ? $overlap->expireAfter(60) : $overlap];
    }

    public function handle(): void
    {
        sleep(3);
    }
}

final class UniqueModelProbe implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->order->id;
    }

    public function handle(): void
    {
        Redis::set('probe:unique-model', 1);
    }
}

#[DeleteWhenMissingModels]
final class UniqueMissingProbe implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->order->id;
    }

    public function handle(): void
    {
        Redis::set('probe:unique-model', 1);
    }
}

// Na primeira execução, o processo morre no meio do handle().
#[Tries(2)]
class DyingUniqueProbe implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public function uniqueId(): string
    {
        return 'dying';
    }

    public function handle(): void
    {
        if (Redis::incr('probe:runs') === 1) {
            pcntl_exec('/bin/true');
        }

        Redis::incr('probe:finished');
    }
}

#[Tries(1)]
final class DyingUniqueOnceProbe extends DyingUniqueProbe {}
