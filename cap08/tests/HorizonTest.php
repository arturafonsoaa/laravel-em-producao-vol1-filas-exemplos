<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\IssueInvoice;
use App\Jobs\Probes\AutoTagged;
use App\Jobs\Probes\KillOnce;
use App\Jobs\Probes\Sleeper;
use App\Jobs\Probes\TagsWithoutModel;
use App\Models\Order;
use App\Services\InvoiceApi;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TagRepository;
use Laravel\Horizon\WaitTimeCalculator;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Confere, com o Horizon de verdade (php artisan horizon num processo à
// parte) e um Redis real, o que o capítulo 8 afirma sobre o Horizon
// 5.52 no Laravel 13.43: a checagem de espera longa, o horizon:snapshot
// que zera a média de runtime, o worker morto que o Horizon repõe e as
// tags.
//
// Os testes de espera longa levam mais de um minuto cada: o Horizon só
// confere a espera uma vez por minuto.
final class HorizonTest extends TestCase
{
    private const DB_FILE = '/tmp/cap08.sqlite';

    private ?Process $horizon = null;

    protected function setUp(): void
    {
        parent::setUp();

        // o Horizon roda em outro processo: o banco tem de ser arquivo
        touch(self::DB_FILE);
        config([
            'queue.default' => 'redis',
            'cache.default' => 'redis',
            'database.connections.sqlite.database' => self::DB_FILE,
            'services.invoice_api.delay_ms' => 0,
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
        // a queue fica na database 0 do Redis, e o cache na 1
        Redis::connection()->flushdb();
        Redis::connection('cache')->flushdb();
    }

    protected function tearDown(): void
    {
        $this->stopHorizon();

        parent::tearDown();
    }

    private function startHorizon(array $env = []): void
    {
        $this->horizon = new Process(
            ['php', 'artisan', 'horizon'],
            base_path(),
            $env + [
                'APP_ENV' => 'testing',
                'CAP08_PROBE' => '1',
                'QUEUE_CONNECTION' => 'redis',
                'CACHE_STORE' => 'redis',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => self::DB_FILE,
                'MAIL_MAILER' => 'log',
            ],
        );
        $this->horizon->setTimeout(null);
        $this->horizon->start();

        // espera o supervisor se registrar
        $this->waitUntil(
            fn () => count(app(SupervisorRepository::class)->all()) > 0,
            30,
        );
    }

    private function stopHorizon(): void
    {
        if ($this->horizon === null) {
            return;
        }

        // mata o master, os supervisors e os workers de uma vez
        exec('pkill -9 -f "artisan horizon"');
        $this->horizon->stop(0);
        $this->horizon = null;
    }

    private function waitUntil(callable $condition, int $seconds): bool
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }
            usleep(250_000);
        }

        return false;
    }

    private function ran(): array
    {
        return Redis::lrange('probe:ran', 0, -1);
    }

    private function longWaits(): array
    {
        return Redis::lrange('probe:long-wait', 0, -1);
    }

    // Os dois testes de espera longa montam o mesmo cenário: um
    // supervisor com um processo, três jobs curtos para o Horizon medir
    // o runtime, e então um job que trava o único worker e 30 jobs
    // atrás dele. Só muda o horizon:snapshot no meio.
    private function stuckWorkerScenario(bool $snapshot): void
    {
        $this->startHorizon([
            'HORIZON_WAIT_DEFAULT' => '10',
            'HORIZON_TIMEOUT' => '150',
            'REDIS_QUEUE_RETRY_AFTER' => '200',
        ]);
        $started = microtime(true);

        foreach (range(1, 3) as $i) {
            Sleeper::dispatch(1);
        }
        $this->assertTrue(
            $this->waitUntil(fn () => count($this->ran()) === 3, 20),
        );
        $metrics = app(MetricsRepository::class);
        $this->assertGreaterThanOrEqual(
            900,
            $metrics->runtimeForQueue('default'),
        );

        if ($snapshot) {
            Artisan::call('horizon:snapshot');
            // a média de runtime sumiu
            $this->assertSame(
                0.0,
                $metrics->runtimeForQueue('default'),
            );
        }

        Sleeper::dispatch(100);
        foreach (range(1, 30) as $i) {
            Sleeper::dispatch(1);
        }
        // uma queue que nenhum supervisor escuta
        foreach (range(1, 5) as $i) {
            Sleeper::dispatch(1)->onQueue('reports');
        }

        // a checagem roda quando o supervisor sobe e de novo um minuto
        // depois; espera até 80 s do início
        $this->waitUntil(
            fn () => $this->longWaits() !== [],
            (int) max(1, 80 - (microtime(true) - $started)),
        );

        // o worker continua preso no job de 100 s
        $this->assertCount(3, $this->ran());
        $this->assertSame(
            30,
            (int) Redis::llen('queues:default'),
        );
    }

    public function test_espera_longa_dispara_com_o_worker_travado(): void
    {
        $this->stuckWorkerScenario(snapshot: false);

        $waits = $this->longWaits();
        $this->assertCount(1, $waits);
        $this->assertStringStartsWith('redis:default=', $waits[0]);
        // 30 jobs × ~1 s de runtime / 1 processo
        $this->assertGreaterThanOrEqual(
            25,
            (int) explode('=', $waits[0])[1],
        );
    }

    public function test_depois_do_snapshot_a_espera_longa_nao_dispara(): void
    {
        $this->stuckWorkerScenario(snapshot: true);

        $this->assertSame([], $this->longWaits());

        // a estimativa de espera é a fila vezes o runtime médio, e o
        // runtime médio é zero até algum job da queue terminar
        $this->assertSame(
            ['redis:default' => 0.0],
            app(WaitTimeCalculator::class)->calculate(),
        );
    }

    public function test_o_snapshot_grava_espera_zero_no_grafico(): void
    {
        $this->startHorizon([
            'HORIZON_TIMEOUT' => '150',
            'REDIS_QUEUE_RETRY_AFTER' => '200',
        ]);

        foreach (range(1, 3) as $i) {
            Sleeper::dispatch(1);
        }
        $this->assertTrue(
            $this->waitUntil(fn () => count($this->ran()) === 3, 20),
        );
        Sleeper::dispatch(100);
        foreach (range(1, 30) as $i) {
            Sleeper::dispatch(1);
        }
        // o worker pegou o job de 100 s; 30 esperam atrás dele
        $this->assertTrue($this->waitUntil(
            fn () => (int) Redis::llen('queues:default') === 30,
            10,
        ));

        // ao vivo (tela inicial e "workload" do painel), a espera existe
        $live = app(WaitTimeCalculator::class)->calculate();
        $this->assertGreaterThanOrEqual(25, $live['redis:default']);

        Artisan::call('horizon:snapshot');

        // no gráfico da queue, o snapshot guarda o runtime que apagou,
        // e uma espera calculada depois de apagar: zero
        $points = app(MetricsRepository::class)
            ->snapshotsForQueue('default');
        $this->assertCount(1, $points);
        $this->assertGreaterThanOrEqual(900, $points[0]->runtime);
        $this->assertSame(0, $points[0]->wait);
    }

    public function test_espera_so_e_calculada_para_queues_dos_supervisors(): void
    {
        $this->startHorizon();

        Sleeper::dispatch(0)->onQueue('reports');

        $this->assertSame(
            ['redis:default'],
            array_keys(app(WaitTimeCalculator::class)->calculate()),
        );
        $this->assertSame(1, (int) Redis::llen('queues:reports'));
    }

    public function test_worker_morto_volta_sozinho_e_o_job_espera_o_retry_after(): void
    {
        $this->startHorizon([
            'HORIZON_TIMEOUT' => '5',
            'REDIS_QUEUE_RETRY_AFTER' => '10',
        ]);

        $dispatched = time();
        KillOnce::dispatch();

        $this->assertTrue(
            $this->waitUntil(fn () => count($this->ran()) === 1, 40),
        );
        $killedAt = (int) Redis::get('probe:killed-once');
        $ranAt = (int) explode(':', $this->ran()[0])[1];

        // o Horizon pôs outro worker no lugar, mas o job só voltou
        // depois do retry_after
        $this->assertGreaterThanOrEqual(10, $ranAt - $dispatched);
        $this->assertLessThanOrEqual(2, $killedAt - $dispatched);
        // e nada foi registrado como falha
        $this->assertSame(
            0,
            app(JobRepository::class)->countFailed(),
        );
    }

    public function test_tags_automaticas_e_tags_do_metodo(): void
    {
        $order = Order::create();
        $model = Order::class . ':' . $order->id;

        AutoTagged::dispatch($order);
        TagsWithoutModel::dispatch($order);
        IssueInvoice::dispatch($order);

        $tags = array_map(
            fn (string $payload) => json_decode($payload, true)['tags'],
            Redis::lrange('queues:default', 0, -1),
        );

        $this->assertSame([$model], $tags[0]);
        // com tags(), a tag do model some se o método não a devolver
        $this->assertSame(['invoice'], $tags[1]);
        $this->assertSame([$model, 'series:1'], $tags[2]);
    }

    public function test_falhas_aparecem_pela_tag_e_jobs_concluidos_so_se_monitorados(): void
    {
        $tags = app(TagRepository::class);
        [$failed, $done, $watched] = [
            Order::create(),
            Order::create(),
            Order::create(),
        ];
        $tag = fn (Order $o) => Order::class . ':' . $o->id;

        $tags->monitor($tag($watched));
        InvoiceApi::reject($failed);

        $this->startHorizon();
        IssueInvoice::dispatch($failed);
        IssueInvoice::dispatch($done);
        IssueInvoice::dispatch($watched);

        $this->assertTrue($this->waitUntil(
            fn () => Order::where('invoice_status', 'issued')
                ->count() === 2,
            30,
        ));
        $this->assertTrue($this->waitUntil(
            fn () => $tags->count('failed:' . $tag($failed)) === 1,
            10,
        ));

        // o job que deu certo, sem tag monitorada, não fica sob a tag
        $this->assertSame(0, $tags->count($tag($done)));
        $this->assertSame(1, $tags->count($tag($watched)));
    }
}
