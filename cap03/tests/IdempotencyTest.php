<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ChargeOrder;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

// Confere, contra um Redis real, o gateway de mentira e um worker de
// verdade (queue:work), o que o capítulo 3 afirma no Laravel 13.43.
final class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'redis']);
        // limpa a queue e o gateway, que guarda tudo no mesmo Redis
        Redis::connection()->flushdb();
        UuidProbe::$uuids = [];
        SnapshotProbe::$seen = [];
        SnapshotProbe::$fail = false;
    }

    // O backoff e o retry_after da RedisQueue usam o relógio do
    // Carbon: avançar o tempo do teste libera o job sem esperar.
    private function after(int $seconds): void
    {
        $this->travel($seconds)->seconds();
    }

    // Roda o worker num processo filho. O timeout do worker chama
    // Worker::kill(), que chama exit: dentro do PHPUnit, mataria o
    // teste. O banco do filho é uma cópia; o resultado volta pelo
    // Redis, que os dois processos compartilham.
    private function workInChild(): void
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
            // o timeout só vale no modo daemon, não com --once
            $this->work();
            pcntl_exec('/bin/true');
        }

        pcntl_waitpid($pid, $status);
        app('redis')->purge();
    }

    /** @return list<string> */
    private function sentKeys(): array
    {
        return Http::recorded()->map(
            fn (array $sent) => $sent[0]->header('Idempotency-Key')[0],
        )->all();
    }

    private function work(int $maxTime = 0): void
    {
        Artisan::call('queue:work', [
            'connection' => 'redis',
            '--stop-when-empty' => $maxTime === 0,
            '--max-time' => $maxTime,
        ]);
    }

    /** @return list<array{id: string, reference: string}> */
    private function charges(): array
    {
        return Http::get(config('services.gateway.url').'/charges')
            ->json();
    }

    public function test_job_rodado_duas_vezes_cobra_uma_vez(): void
    {
        $order = Order::create(['total_cents' => 4990]);

        ChargeOrder::dispatch($order);
        ChargeOrder::dispatch($order);
        $this->work();

        $this->assertCount(1, $this->charges());
        $this->assertSame(1, Payment::count());
        $this->assertSame('charged', $order->fresh()->charge_status);
    }

    public function test_resposta_perdida_nao_duplica_a_cobranca(): void
    {
        // o gateway cobra, mas responde depois do timeout do cliente
        Http::post(config('services.gateway.url').'/_atraso/25');
        $order = Order::create(['total_cents' => 4990]);

        ChargeOrder::dispatch($order);
        // 1ª tentativa: 20 s e ConnectionException; 2ª: 10 s depois
        $this->work(maxTime: 40);

        $this->assertCount(1, $this->charges());
        $this->assertSame('charged', $order->fresh()->charge_status);
    }

    public function test_o_retry_reenvia_a_mesma_chave(): void
    {
        Http::fake([
            '*/charges' => Http::sequence()
                ->pushFailedConnection()
                ->push(['id' => 'ch_1']),
        ]);
        $job = new ChargeOrder(
            Order::create(['total_cents' => 4990]),
        );

        try {
            $job->handle();
        } catch (ConnectionException) {
            // a 1ª tentativa não sabe se cobrou
        }
        $job->handle();

        $keys = Http::recorded()->map(
            fn (array $sent) => $sent[0]->header('Idempotency-Key'),
        );
        $this->assertCount(2, $keys);
        $this->assertCount(1, $keys->unique());
    }

    public function test_409_volta_a_fila_e_repete_a_chave(): void
    {
        // 409: outra requisição com a mesma chave ainda em execução
        Http::fake([
            '*/charges' => Http::sequence()
                ->push(['error' => 'idempotency_key_in_use'], 409)
                ->push(['id' => 'ch_1']),
        ]);
        $order = Order::create(['total_cents' => 4990]);

        ChargeOrder::dispatch($order);
        $this->work();

        // o throw() virou o 409 em exceção, e o worker devolveu o
        // job à fila com o #[Backoff(10)]
        $this->assertSame('pending', $order->fresh()->charge_status);
        $this->assertSame(1, Redis::zcard('queues:default:delayed'));
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $this->after(11);
        $this->work();

        $key = "order-{$order->id}-charge";
        $this->assertSame([$key, $key], $this->sentKeys());
        $this->assertSame('charged', $order->fresh()->charge_status);
    }

    public function test_500_guardado_so_sai_com_chave_nova(): void
    {
        // como na Stripe: a chave original devolve sempre o 500
        // guardado; só a chave nova chega a cobrar
        Http::fake(fn (Request $request) => str_contains(
            $request->header('Idempotency-Key')[0],
            '-retry-',
        )
            ? Http::response(['id' => 'ch_1'])
            : Http::response(['error' => 'api_error'], 500));
        $order = Order::create(['total_cents' => 4990]);

        // as três tentativas do #[Tries(3)], com o backoff entre elas
        ChargeOrder::dispatch($order);
        $this->work();
        $this->after(11);
        $this->work();
        $this->after(11);
        $this->work();

        $failed = DB::table('failed_jobs')->first();
        $this->assertStringStartsWith(
            RequestException::class,
            $failed->exception,
        );

        // reconciliação: o gateway não tem cobrança com essa
        // reference, e alguém decide cobrar de novo
        Payment::where('order_id', $order->id)
            ->update(['status' => 'failed']);
        $order->increment('charge_retries');
        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->work();

        // o queue:retry relê o pedido e monta a chave nova
        $key = "order-{$order->id}-charge";
        $this->assertSame(
            [$key, $key, $key, "{$key}-retry-1"],
            $this->sentKeys(),
        );
        $this->assertSame('charged', $order->fresh()->charge_status);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(
            2,
            Payment::where('order_id', $order->id)->count(),
        );
    }

    public function test_timeout_nao_devolve_o_job_quem_devolve_e_o_retry_after(): void
    {
        TimeoutProbe::dispatch();
        $this->workInChild();

        // o worker estourou o timeout e se matou; o job continua
        // reservado, e não na fila nem no backoff
        $this->assertNotNull(Redis::get('probe:killed'));
        $this->assertSame(['1'], Redis::lrange('probe:timeout', 0, -1));
        $this->assertSame(0, Redis::llen('queues:default'));
        $this->assertSame(0, Redis::zcard('queues:default:delayed'));
        $this->assertSame(1, Redis::zcard('queues:default:reserved'));

        // antes do retry_after, nenhum worker vê o job
        $retryAfter = config('queue.connections.redis.retry_after');
        $this->after($retryAfter - 5);
        $this->work();
        $this->assertSame(['1'], Redis::lrange('probe:timeout', 0, -1));

        // vencido o retry_after, a queue devolve o job
        $this->after(6);
        $this->work();
        $this->assertSame(
            ['1', '2'],
            Redis::lrange('probe:timeout', 0, -1),
        );
    }

    public function test_first_or_create_so_protege_com_indice_unico(): void
    {
        $order = Order::create(['total_cents' => 4990]);
        Schema::create('payments_without_index', function (
            Blueprint $table,
        ): void {
            $table->id();
            $table->foreignId('order_id');
            $table->string('idempotency_key');
            $table->unsignedInteger('amount_cents');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        $row = [
            'order_id' => $order->id,
            'idempotency_key' => "order-{$order->id}-charge",
            'amount_cents' => 4990,
        ];

        // outro processo grava a mesma chave logo depois do select
        // do first(), antes do create() do firstOrCreate(). Fora do
        // savepoint que o createOrFirst() abre, como faria um
        // processo de verdade
        $pending = ['payments', 'payments_without_index'];
        DB::listen(function ($query) use (&$pending, $row): void {
            foreach ($pending as $i => $table) {
                if (str_starts_with($query->sql, 'select')
                    && str_contains($query->sql, "\"{$table}\"")) {
                    unset($pending[$i]);
                    DB::table($table)->insert($row);
                }
            }
        });

        $payment = Payment::firstOrCreate(
            ['idempotency_key' => $row['idempotency_key']],
            ['order_id' => $order->id, 'amount_cents' => 4990],
        );
        PaymentWithoutIndex::firstOrCreate(
            ['idempotency_key' => $row['idempotency_key']],
            ['order_id' => $order->id, 'amount_cents' => 4990],
        );

        // com o índice: o insert é recusado, e o método devolve a
        // linha que o outro processo criou
        $this->assertSame(1, Payment::count());
        $this->assertSame(Payment::first()->id, $payment->id);
        // sem o índice: duas linhas para a mesma chave
        $this->assertSame(2, PaymentWithoutIndex::count());
    }

    public function test_ordem_invertida_marca_pago_sem_cobrar(): void
    {
        // a 1ª tentativa marca o pedido e cai ao chamar o gateway
        Http::fake([
            '*/charges' => Http::sequence()
                ->pushFailedConnection()
                ->push(['id' => 'ch_1']),
        ]);
        $order = Order::create(['total_cents' => 4990]);

        InvertedChargeProbe::dispatch($order);
        $this->work();

        // o retry viu o pedido marcado e saiu sem cobrar
        $this->assertCount(1, Http::recorded());
        $this->assertSame('charged', $order->fresh()->charge_status);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_valor_mudado_entre_tentativas_usa_o_da_primeira(): void
    {
        $order = Order::create(['total_cents' => 4990]);
        // a 1ª tentativa gravou o pagamento e caiu antes de cobrar
        Payment::create([
            'order_id' => $order->id,
            'idempotency_key' => "order-{$order->id}-charge",
            'amount_cents' => 4990,
        ]);
        $order->update(['total_cents' => 5990]);

        ChargeOrder::dispatch($order);
        $this->work();

        $this->assertSame(4990, $this->charges()[0]['amount']);
    }

    public function test_uuid_e_o_mesmo_no_retry_e_no_queue_retry(): void
    {
        UuidProbe::dispatch();
        // duas tentativas, as duas falham
        $this->work();
        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->work();

        $this->assertCount(4, UuidProbe::$uuids);
        $this->assertCount(1, array_unique(UuidProbe::$uuids));
    }

    public function test_cada_dispatch_tem_um_uuid_novo(): void
    {
        UuidProbe::dispatch();
        UuidProbe::dispatch();
        $this->work();

        $this->assertCount(2, array_unique(UuidProbe::$uuids));
    }

    public function test_model_e_relido_e_o_escalar_fica_como_no_dispatch(): void
    {
        $order = Order::create(['total_cents' => 4990]);

        SnapshotProbe::dispatch($order, $order->total_cents);
        // o pedido muda entre o dispatch e a execução
        $order->update(['total_cents' => 5990]);
        $this->work();

        $this->assertSame(
            ['model' => 5990, 'escalar' => 4990],
            SnapshotProbe::$seen,
        );
    }

    public function test_escalar_fica_como_no_dispatch_no_queue_retry(): void
    {
        $order = Order::create(['total_cents' => 4990]);
        SnapshotProbe::$fail = true;

        SnapshotProbe::dispatch($order, $order->total_cents);
        $this->work();
        $this->assertSame(1, DB::table('failed_jobs')->count());

        // o pedido muda, e o job é reprocessado dias depois
        $order->update(['total_cents' => 5990]);
        SnapshotProbe::$fail = false;
        $this->after(3 * 24 * 3600);
        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->work();

        $this->assertSame(
            ['model' => 5990, 'escalar' => 4990],
            SnapshotProbe::$seen,
        );
    }

    public function test_dispatch_em_transacao_desfeita_roda_mesmo_assim(): void
    {
        $this->rollbackAfter(function (): void {
            $order = Order::create(['total_cents' => 4990]);
            SnapshotProbe::dispatch($order, 4990);
        });

        // o job foi para a fila antes do rollback
        $this->assertSame(1, Queue::connection('redis')->size());
        $this->work();

        $failed = DB::table('failed_jobs')->first();
        $this->assertStringStartsWith(
            ModelNotFoundException::class,
            $failed->exception,
        );
    }

    public function test_after_commit_descarta_o_job_no_rollback(): void
    {
        $this->rollbackAfter(function (): void {
            $order = Order::create(['total_cents' => 4990]);
            SnapshotProbe::dispatch($order, 4990)->afterCommit();
        });

        $this->assertSame(0, Queue::connection('redis')->size());
    }

    public function test_after_commit_despacha_depois_do_commit(): void
    {
        DB::transaction(function (): void {
            $order = Order::create(['total_cents' => 4990]);
            SnapshotProbe::dispatch($order, 4990)->afterCommit();

            // dentro da transação, nada na fila ainda
            $this->assertSame(0, Queue::connection('redis')->size());
        });

        $this->assertSame(1, Queue::connection('redis')->size());
    }

    private function rollbackAfter(callable $work): void
    {
        try {
            DB::transaction(function () use ($work): void {
                $work();

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
    }
}

#[Tries(2)]
final class UuidProbe implements ShouldQueue
{
    use Queueable;

    /** @var list<string> */
    public static array $uuids = [];

    public function handle(): void
    {
        self::$uuids[] = $this->job->uuid();

        throw new RuntimeException('falha de propósito');
    }
}

final class SnapshotProbe implements ShouldQueue
{
    use Queueable;

    /** @var array{model?: int, escalar?: int} */
    public static array $seen = [];

    public static bool $fail = false;

    public function __construct(
        public readonly Order $order,
        public readonly int $totalAtDispatch,
    ) {}

    public function handle(): void
    {
        if (self::$fail) {
            throw new RuntimeException('falha de propósito');
        }

        self::$seen = [
            'model' => $this->order->total_cents,
            'escalar' => $this->totalAtDispatch,
        ];
    }
}

// A 1ª tentativa estoura o #[Timeout(2)]; as outras terminam logo.
#[Tries(3)]
#[Timeout(2)]
final class TimeoutProbe implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('probe:timeout', [$this->attempts()]);

        if ($this->attempts() === 1) {
            sleep(10);
        }
    }
}

// A guarda de estado com a ordem trocada: marca o pedido antes de
// chamar o gateway.
#[Tries(3)]
final class InvertedChargeProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function handle(): void
    {
        if ($this->order->charge_status === 'charged') {
            return;
        }

        $this->order->update(['charge_status' => 'charged']);

        Http::baseUrl(config('services.gateway.url'))
            ->post('charges', [
                'amount' => $this->order->total_cents,
                'reference' => "order-{$this->order->id}",
            ])
            ->throw();
    }
}

// A tabela payments sem o índice único na chave.
final class PaymentWithoutIndex extends Model
{
    protected $table = 'payments_without_index';

    protected $guarded = [];
}
