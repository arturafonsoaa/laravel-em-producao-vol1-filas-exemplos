<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\CloseMonth;
use App\Actions\InvoiceOrder;
use App\Models\MonthlyClosing;
use App\Models\Order;
use App\Services\InvoiceApi;
use App\Services\Mailbox;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;
use Throwable;

// Confere, contra um Redis real e um worker de verdade (queue:work),
// o que o capítulo 7 afirma sobre chains e batches no Laravel 13.43.
final class BatchesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'redis',
            'cache.default' => 'redis',
            'services.invoice_api.delay_ms' => 0,
        ]);
        Redis::connection()->flushdb();
        Probe::$fail = [];
        file_put_contents(storage_path('logs/laravel.log'), '');
    }

    private function work(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'redis',
            '--stop-when-empty' => true,
        ]);
    }

    // Roda o worker num processo filho e devolve o pid dele. Um timeout
    // mata o worker (Worker::kill() chama exit), e o filho morre no
    // lugar do PHPUnit. O banco do filho é uma cópia: o resultado volta
    // pelo Redis, que os dois processos compartilham.
    private function workInChild(): int
    {
        $pid = pcntl_fork();

        if ($pid === 0) {
            app('redis')->purge();
            Worker::killUsing(static function (int $status): void {
                Redis::set('probe:killed', $status);
                // sem posix, kill() chamaria exit e os shutdown
                // handlers do PHPUnit rodariam no filho
                pcntl_exec('/bin/true');
            });
            $this->work();
            pcntl_exec('/bin/true');
        }

        pcntl_waitpid($pid, $status);
        app('redis')->purge();

        return $pid;
    }

    private function row(string $id): ?object
    {
        return DB::table('job_batches')->where('id', $id)->first();
    }

    private function ran(): array
    {
        return Redis::lrange('probe:ran', 0, -1);
    }

    // --- chains -------------------------------------------------------

    public function test_chain_para_no_elo_que_falha_e_chama_o_catch(): void
    {
        $order = Order::create()->refresh();
        InvoiceApi::reject($order);

        (new InvoiceOrder)($order);
        $this->work();

        $this->assertSame([], Mailbox::sentTo($order->email));
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString(
            "nota do pedido {$order->id} parou",
            file_get_contents(storage_path('logs/laravel.log')),
        );
    }

    public function test_queue_retry_do_elo_que_falhou_retoma_a_chain(): void
    {
        $order = Order::create();
        InvoiceApi::reject($order);
        (new InvoiceOrder)($order);
        $this->work();

        InvoiceApi::reject($order, false);
        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->work();

        // o payload do IssueInvoice carregava o SendInvoiceEmail
        $order->refresh();
        $this->assertSame('issued', $order->invoice_status);
        $this->assertSame(
            ["Nota {$order->invoice_number}"],
            Mailbox::sentTo($order->email),
        );
    }

    public function test_elo_com_model_apagado_encerra_a_chain_sem_aviso(): void
    {
        $order = Order::create();
        $caught = 'probe:chain-catch';

        Bus::chain([
            new MissingModelProbe($order),
            new Probe('depois'),
        ])->catch(static fn (Throwable $e) => Redis::set($caught, 1))
            ->dispatch();

        $order->delete();
        $this->work();

        // nenhum elo seguinte, nenhum catch, nada em failed_jobs
        $this->assertSame([], $this->ran());
        $this->assertNull(Redis::get($caught));
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, Redis::llen('queues:default'));
    }

    public function test_delete_dentro_do_job_nao_para_a_chain(): void
    {
        Bus::chain([
            new Probe('apaga', delete: true),
            new Probe('depois'),
        ])->dispatch();
        $this->work();

        $this->assertSame(['apaga', 'depois'], $this->ran());
    }

    // --- batches: contadores e callbacks ------------------------------

    public function test_sem_allow_failures_a_falha_cancela_e_o_then_nao_roda(): void
    {
        Probe::$fail = ['b'];

        $batch = Bus::batch([
            new Probe('a'), new Probe('b'), new Probe('c'),
        ])->then(static fn () => Redis::set('probe:then', 1))
            ->catch(static fn () => Redis::incr('probe:catch'))
            ->finally(static fn () => Redis::set('probe:finally', 1))
            ->dispatch();
        $this->work();

        $row = $this->row($batch->id);
        $this->assertSame(1, (int) $row->pending_jobs);
        $this->assertSame(1, (int) $row->failed_jobs);
        $this->assertNotNull($row->cancelled_at);
        // cancel() grava finished_at junto: finished() diz true
        $this->assertNotNull($row->finished_at);
        $this->assertTrue(Bus::findBatch($batch->id)->finished());

        $this->assertNull(Redis::get('probe:then'));
        $this->assertSame('1', Redis::get('probe:catch'));
        $this->assertSame('1', Redis::get('probe:finally'));
        // os jobs sem SkipIfBatchCancelled rodaram depois da falha
        $this->assertSame(['a', 'c'], $this->ran());
    }

    public function test_com_allow_failures_finally_roda_e_o_batch_fica_aberto(): void
    {
        Probe::$fail = ['b', 'c'];

        $batch = Bus::batch([
            new Probe('a'), new Probe('b'), new Probe('c'),
        ])->allowFailures()
            ->then(static fn () => Redis::set('probe:then', 1))
            ->catch(static fn () => Redis::incr('probe:catch'))
            ->finally(static fn () => Redis::incr('probe:finally'))
            ->dispatch();
        $this->work();

        $row = $this->row($batch->id);
        $this->assertSame(2, (int) $row->pending_jobs);
        $this->assertSame(2, (int) $row->failed_jobs);
        $this->assertNull($row->cancelled_at);
        $this->assertNull($row->finished_at);

        $this->assertNull(Redis::get('probe:then'));
        // catch só na primeira falha, mesmo com allowFailures()
        $this->assertSame('1', Redis::get('probe:catch'));
        $this->assertSame('1', Redis::get('probe:finally'));
    }

    public function test_retry_batch_que_da_certo_roda_o_then_depois_do_finally(): void
    {
        Probe::$fail = ['b'];

        $batch = Bus::batch([new Probe('a'), new Probe('b')])
            ->allowFailures()
            ->then(static fn () => Redis::rpush('probe:cb', 'then'))
            ->finally(static fn () => Redis::rpush('probe:cb', 'finally'))
            ->dispatch();
        $this->work();

        Probe::$fail = [];
        Artisan::call('queue:retry-batch', ['id' => [$batch->id]]);
        $this->work();

        $this->assertSame(
            ['finally', 'then'],
            Redis::lrange('probe:cb', 0, -1),
        );
        $fresh = Bus::findBatch($batch->id);
        $this->assertSame(0, $fresh->pendingJobs);
        // a falha antiga continua contada; a lista de ids esvazia
        $this->assertSame(1, $fresh->failedJobs);
        $this->assertSame([], $fresh->failedJobIds);
        $this->assertTrue($fresh->finished());
    }

    public function test_retry_num_batch_cancelado_tambem_roda_o_then(): void
    {
        Probe::$fail = ['b'];

        $batch = Bus::batch([new Probe('a'), new Probe('b')])
            ->then(static fn () => Redis::set('probe:then', 1))
            ->dispatch();
        $this->work();
        $this->assertTrue(Bus::findBatch($batch->id)->cancelled());

        Probe::$fail = [];
        Artisan::call('queue:retry-batch', ['id' => [$batch->id]]);
        $this->work();

        $this->assertSame('1', Redis::get('probe:then'));
        $this->assertTrue(Bus::findBatch($batch->id)->cancelled());
    }

    public function test_excecao_no_then_nao_falha_o_job(): void
    {
        $batch = Bus::batch([new Probe('a')])
            ->then(static fn () => throw new RuntimeException('no then'))
            ->dispatch();
        $this->work();

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertTrue(Bus::findBatch($batch->id)->finished());
        $this->assertStringContainsString(
            'no then',
            file_get_contents(storage_path('logs/laravel.log')),
        );
    }

    public function test_a_closure_vai_com_o_codigo_para_a_coluna_options(): void
    {
        $batch = Bus::batch([new Probe('a')])
            ->then(static fn () => Redis::set('marca-no-codigo', 1))
            ->dispatch();

        $this->assertStringContainsString(
            'marca-no-codigo',
            $this->row($batch->id)->options,
        );
    }

    public function test_job_sem_batchable_e_recusado_no_batch(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'does not use the Batchable trait',
        );

        Bus::batch([new NotBatchable]);
    }

    public function test_callback_roda_no_worker_do_ultimo_job_e_no_timeout_dele(): void
    {
        Bus::batch([new TimedProbe])
            ->then(static function (): void {
                Redis::set('probe:then-pid', getmypid());
                Redis::set('probe:then-start', 1);
                sleep(3);
                Redis::set('probe:then-end', 1);
            })
            ->dispatch();

        $pid = $this->workInChild();

        // o job terminou; o then rodou no mesmo processo e foi
        // interrompido pelo #[Timeout(1)] do job
        $this->assertSame(['timed'], $this->ran());
        $this->assertSame((string) $pid, Redis::get('probe:then-pid'));
        $this->assertSame('1', Redis::get('probe:then-start'));
        $this->assertNull(Redis::get('probe:then-end'));
        $this->assertSame(
            (string) Worker::EXIT_ERROR,
            Redis::get('probe:killed'),
        );
    }

    // --- cancelamento -------------------------------------------------

    public function test_batch_cancelado_sem_middleware_continua_rodando(): void
    {
        $batch = Bus::batch([new Probe('a'), new Probe('b')])
            ->dispatch();
        $batch->cancel();
        $this->work();

        $this->assertSame(['a', 'b'], $this->ran());
    }

    public function test_skip_conta_como_sucesso_e_o_then_roda_no_cancelado(): void
    {
        $batch = Bus::batch([
            new Probe('a', skip: true),
            new Probe('b', skip: true),
        ])->then(static fn () => Redis::set('probe:then', 1))
            ->dispatch();
        $batch->cancel();
        $this->work();

        $this->assertSame([], $this->ran());
        $fresh = Bus::findBatch($batch->id);
        $this->assertSame(0, $fresh->pendingJobs);
        $this->assertSame('1', Redis::get('probe:then'));
    }

    // --- fechamento do mês --------------------------------------------

    public function test_fechamento_com_falha_fica_incompleto_e_o_retry_conclui(): void
    {
        config(['closing.chunk' => 2]);
        $orders = collect(range(1, 5))->map(fn () => Order::create());
        InvoiceApi::reject($orders[3]);

        $closing = MonthlyClosing::create(['month' => '2026-10']);
        $batch = (new CloseMonth)($closing);
        $this->work();

        // três loaders (faixas de 2 ids) e cinco IssueInvoice
        $this->assertSame(8, Bus::findBatch($batch->id)->totalJobs);
        $closing->refresh();
        $this->assertSame('incomplete', $closing->status);
        $this->assertSame(1, $closing->missing);
        $this->assertSame([], Mailbox::sentTo('financeiro@example.com'));

        InvoiceApi::reject($orders[3], false);
        Artisan::call('queue:retry-batch', ['id' => [$batch->id]]);
        $this->work();

        $this->assertSame('done', $closing->refresh()->status);
        $this->assertCount(
            1,
            Mailbox::sentTo('financeiro@example.com'),
        );
        $this->assertSame(
            5,
            Order::where('invoice_status', 'issued')->count(),
        );
    }

    public function test_fechamento_cancelado_nao_emite_nem_manda_relatorio(): void
    {
        $orders = collect(range(1, 3))->map(fn () => Order::create());
        $closing = MonthlyClosing::create(['month' => '2026-10']);
        (new CloseMonth)($closing);

        $closing->refresh()->cancel();
        $this->work();

        $this->assertSame('cancelled', $closing->refresh()->status);
        $this->assertSame(
            0,
            Order::where('invoice_status', 'issued')->count(),
        );
        $this->assertSame([], Mailbox::sentTo('financeiro@example.com'));
    }

    public function test_loader_impede_que_o_batch_termine_no_meio_da_carga(): void
    {
        config(['closing.chunk' => 1]);
        collect(range(1, 3))->each(fn () => Order::create());
        $closing = MonthlyClosing::create(['month' => '2026-10']);

        $batch = (new CloseMonth)($closing);
        $this->assertSame(3, $batch->pendingJobs);

        // o primeiro loader roda: soma o IssueInvoice antes de sair
        Artisan::call('queue:work', [
            'connection' => 'redis',
            '--once' => true,
        ]);
        $fresh = Bus::findBatch($batch->id);
        $this->assertSame(4, $fresh->totalJobs);
        $this->assertSame(3, $fresh->pendingJobs);
        $this->assertFalse($fresh->finished());
    }

    public function test_add_de_fora_do_batch_chega_depois_do_then(): void
    {
        $batch = Bus::batch([new Probe('a')])
            ->then(static fn () => Redis::incr('probe:then'))
            ->dispatch();
        $this->work();

        // o job do batch terminou antes do add(): o then já rodou e o
        // batch consta como terminado, sem o job que ainda viria
        $this->assertSame('1', Redis::get('probe:then'));
        $this->assertTrue(Bus::findBatch($batch->id)->finished());

        Bus::findBatch($batch->id)->add([new Probe('b')]);
        $this->work();

        // o job tardio roda, e o then roda de novo
        $this->assertSame(['a', 'b'], $this->ran());
        $this->assertSame('2', Redis::get('probe:then'));
    }

    // --- limpeza ------------------------------------------------------

    public function test_prune_so_apaga_o_batch_preso_com_unfinished(): void
    {
        Probe::$fail = ['b'];
        $batch = Bus::batch([new Probe('b')])
            ->allowFailures()
            ->dispatch();
        $this->work();
        DB::table('job_batches')->update([
            'created_at' => now()->subDays(5)->getTimestamp(),
        ]);

        Artisan::call('queue:prune-batches', ['--hours' => 48]);
        $this->assertNotNull($this->row($batch->id));

        Artisan::call('queue:prune-batches', [
            '--hours' => 48,
            '--unfinished' => 72,
        ]);
        $this->assertNull($this->row($batch->id));
    }

    public function test_batch_cancelado_sai_no_prune_padrao(): void
    {
        Probe::$fail = ['b'];
        $batch = Bus::batch([new Probe('a'), new Probe('b')])
            ->then(static fn () => Redis::set('probe:then', 1))
            ->dispatch();
        $this->work();
        $this->assertTrue(Bus::findBatch($batch->id)->cancelled());

        $old = now()->subDays(5)->getTimestamp();
        DB::table('job_batches')->update([
            'created_at' => $old,
            'finished_at' => $old,
        ]);

        // sem --unfinished: o cancelamento gravou finished_at
        Artisan::call('queue:prune-batches', ['--hours' => 48]);
        $this->assertNull($this->row($batch->id));
        $this->assertNull(Redis::get('probe:then'));
    }

    public function test_depois_do_prune_o_retry_nao_tem_batch_nem_callbacks(): void
    {
        Probe::$fail = ['b'];
        $batch = Bus::batch([new Probe('a'), new Probe('b')])
            ->allowFailures()
            ->then(static fn () => Redis::set('probe:then', 1))
            ->dispatch();
        $this->work();
        DB::table('job_batches')->update([
            'created_at' => now()->subDays(5)->getTimestamp(),
        ]);
        Artisan::call('queue:prune-batches', [
            '--hours' => 48,
            '--unfinished' => 72,
        ]);
        $this->assertNull($this->row($batch->id));

        Probe::$fail = [];
        $code = Artisan::call('queue:retry-batch', [
            'id' => [$batch->id],
        ]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString(
            'Unable to find a batch',
            Artisan::output(),
        );

        // o job em failed_jobs volta e roda, mas não há batch a avisar
        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->work();
        $this->assertSame(['a', 'b'], $this->ran());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertNull(Redis::get('probe:then'));
    }
}

// Job de teste: anota que rodou, ou falha se o nome estiver em $fail.
#[Tries(1)]
final class Probe implements ShouldQueue
{
    use Batchable;
    use Queueable;

    /** @var list<string> */
    public static array $fail = [];

    public function __construct(
        public readonly string $name,
        public readonly bool $delete = false,
        public readonly bool $skip = false,
    ) {}

    public function middleware(): array
    {
        return $this->skip ? [new SkipIfBatchCancelled] : [];
    }

    public function handle(): void
    {
        if (in_array($this->name, self::$fail, true)) {
            throw new RuntimeException("falhou {$this->name}");
        }

        Redis::rpush('probe:ran', $this->name);

        if ($this->delete) {
            $this->delete();
        }
    }
}

#[DeleteWhenMissingModels]
final class MissingModelProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function handle(): void
    {
        Redis::rpush('probe:ran', 'missing');
    }
}

#[Tries(1)]
#[Timeout(1)]
final class TimedProbe implements ShouldQueue
{
    use Batchable;
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:ran', 'timed');
    }
}

// Sem Batchable: o Bus::batch() recusa.
final class NotBatchable implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}
