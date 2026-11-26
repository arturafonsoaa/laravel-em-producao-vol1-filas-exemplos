<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\Probes\Sleeper;
use App\Notifications\QueueAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

// Confere, contra um Redis real e queue:work de verdade, o
// monitoramento sem Horizon do capítulo 8 (Laravel 13.43): o
// queue:monitor, o heartbeat (monitor:queues) e o alerta de batch
// aberto (monitor:batches).
final class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'redis',
            'cache.default' => 'redis',
            'services.ops.mail' => 'ops@example.com',
            'monitoring.queues' => ['redis:default' => 120],
            'monitoring.batch_hours' => 6,
        ]);
        // a queue fica na database 0 do Redis, e o cache na 1
        Redis::connection()->flushdb();
        Redis::connection('cache')->flushdb();
        Notification::fake();
    }

    private function work(string $queue = 'default'): void
    {
        Artisan::call('queue:work', [
            'connection' => 'redis',
            '--queue' => $queue,
            '--stop-when-empty' => true,
        ]);
    }

    /** @return list<QueueAlert> */
    private function alerts(): array
    {
        $alerts = [];

        // [classe do notifiable][chave][classe da notificação][]
        foreach (Notification::sentNotifications() as $byKey) {
            foreach ($byKey as $byClass) {
                foreach ($byClass[QueueAlert::class] ?? [] as $sent) {
                    $alerts[] = $sent['notification'];
                }
            }
        }

        return $alerts;
    }

    /** @return list<string> */
    private function alertSubjects(): array
    {
        return array_map(fn (QueueAlert $a) => $a->subject, $this->alerts());
    }

    // Segundos que o alerta informa ("O heartbeat espera há N s.").
    private function reportedWait(QueueAlert $alert): int
    {
        preg_match('/há (\d+) s/', $alert->lines[0], $m);

        return (int) $m[1];
    }

    // --- queue:monitor --------------------------------------------------

    public function test_queue_monitor_conta_jobs_e_nao_olha_a_idade(): void
    {
        foreach (range(1, 3) as $i) {
            Sleeper::dispatch(0);
        }

        // ninguém processa por uma hora: abaixo do --max, nada
        $this->travel(1)->hour();
        Artisan::call('queue:monitor', [
            'queues' => 'redis:default',
            '--max' => 1000,
        ]);
        $this->assertSame([], $this->alertSubjects());
        $this->assertStringContainsString(
            '1 hour ago',
            Artisan::output(),
        );

        // o evento só sai quando o tamanho chega ao --max
        Artisan::call('queue:monitor', [
            'queues' => 'redis:default',
            '--max' => 3,
        ]);
        $this->assertSame(
            ['redis:default cheia'],
            $this->alertSubjects(),
        );
    }

    public function test_queue_monitor_nao_ve_a_queue_vazia_sem_worker(): void
    {
        // sem worker e sem job: tamanho 0, nada a avisar
        Artisan::call('queue:monitor', [
            'queues' => 'redis:default',
            '--max' => 1,
        ]);

        $this->assertSame([], $this->alertSubjects());
    }

    // --- heartbeat ------------------------------------------------------

    public function test_heartbeat_com_worker_nao_alerta(): void
    {
        foreach (range(1, 5) as $minute) {
            Artisan::call('monitor:queues');
            $this->work();
            $this->travel(61)->seconds();
        }

        $this->assertSame([], $this->alertSubjects());
    }

    public function test_heartbeat_sem_worker_alerta_depois_do_limite(): void
    {
        Artisan::call('monitor:queues');
        $this->assertSame(1, Queue::size('default'));

        // 61 s: abaixo do limite de 120
        $this->travel(61)->seconds();
        Artisan::call('monitor:queues');
        $this->assertSame([], $this->alertSubjects());

        // 122 s: alerta
        $this->travel(61)->seconds();
        Artisan::call('monitor:queues');
        $this->assertSame(
            ['redis:default parada'],
            $this->alertSubjects(),
        );

        // até o triplo do limite (360 s), nem alerta repetido nem
        // heartbeat novo
        foreach (range(1, 3) as $minute) {
            $this->travel(61)->seconds();
            Artisan::call('monitor:queues');
        }
        $this->assertCount(1, $this->alertSubjects());
        $this->assertSame(1, Queue::size('default'));

        // 366 s: passou do triplo, e o comando manda outro heartbeat
        $this->travel(61)->seconds();
        Artisan::call('monitor:queues');
        $this->assertCount(1, $this->alertSubjects());
        $this->assertSame(2, Queue::size('default'));

        // o worker volta, pega os heartbeats, e o ciclo recomeça
        $this->work();
        Artisan::call('monitor:queues');
        $this->assertSame(1, Queue::size('default'));
    }

    public function test_alerta_conta_a_espera_desde_o_primeiro_heartbeat(): void
    {
        Artisan::call('monitor:queues');
        $start = now()->getTimestamp();

        // workers parados por 15 minutos, com o comando a cada minuto:
        // passa do triplo do limite (360 s) e do prazo de 10 minutos
        // do alerta repetido
        foreach (range(1, 15) as $minute) {
            $this->travel(61)->seconds();

            // o TTL de 10 minutos do alerta repetido corre em tempo
            // real no Redis, não com o travel(): vence aqui à mão
            if ($minute === 13) {
                Cache::forget('queue-alert:redis:default');
            }

            Artisan::call('monitor:queues');
        }
        $elapsed = now()->getTimestamp() - $start;

        $alerts = $this->alerts();
        $this->assertCount(2, $alerts);
        // houve redespacho no caminho
        $this->assertGreaterThan(1, Queue::size('default'));
        // o segundo alerta informa a espera desde o primeiro heartbeat
        $second = $this->reportedWait($alerts[1]);
        $this->assertGreaterThanOrEqual(600, $second);
        $this->assertLessThanOrEqual($elapsed, $second);
    }

    public function test_heartbeat_perdido_e_redespachado_e_o_alerta_para(): void
    {
        Artisan::call('monitor:queues');

        // o heartbeat some da fila sem rodar; a chave fica no cache
        Artisan::call('queue:clear', [
            'connection' => 'redis',
            '--force' => true,
        ]);
        $this->assertSame(0, Queue::size('default'));

        // com o worker rodando, o alerta sai no limite...
        $this->travel(122)->seconds();
        $this->work();
        Artisan::call('monitor:queues');
        $this->assertSame(
            ['redis:default parada'],
            $this->alertSubjects(),
        );

        // ...e, passado o triplo, um heartbeat novo
        $this->travel(245)->seconds();
        Artisan::call('monitor:queues');
        $this->assertSame(1, Queue::size('default'));

        // o worker o processa, e por onze minutos (mais que o prazo de
        // 10 do alerta repetido) nada mais é avisado
        foreach (range(1, 11) as $minute) {
            $this->work();
            $this->travel(61)->seconds();
            Artisan::call('monitor:queues');
        }
        $this->assertCount(1, $this->alertSubjects());
    }

    public function test_heartbeat_pega_a_queue_que_nenhum_worker_escuta(): void
    {
        config(['monitoring.queues' => [
            'redis:default' => 120,
            'redis:emails' => 120,
        ]]);

        foreach (range(1, 3) as $minute) {
            Artisan::call('monitor:queues');
            // o worker só escuta a default
            $this->work('default');
            $this->travel(61)->seconds();
        }
        Artisan::call('monitor:queues');

        $this->assertSame(
            ['redis:emails parada'],
            $this->alertSubjects(),
        );
    }

    // --- batches --------------------------------------------------------

    public function test_batch_aberto_alem_do_prazo_alerta(): void
    {
        Bus::batch([new Sleeper(0), new Sleeper(0)])
            ->name('fechamento 2026-10')
            ->dispatch();

        // nenhum worker processa o batch
        $this->travel(5)->hours();
        Artisan::call('monitor:batches');
        $this->assertSame([], $this->alertSubjects());

        $this->travel(2)->hours();
        Artisan::call('monitor:batches');
        $this->assertSame(
            ['1 batch(es) aberto(s)'],
            $this->alertSubjects(),
        );
    }

    public function test_batch_terminado_nao_alerta(): void
    {
        Bus::batch([new Sleeper(0), new Sleeper(0)])
            ->name('fechamento 2026-10')
            ->dispatch();
        $this->work();

        $this->travel(7)->hours();
        Artisan::call('monitor:batches');

        $this->assertSame([], $this->alertSubjects());
    }
}
