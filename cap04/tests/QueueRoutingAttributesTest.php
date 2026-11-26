<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Connection;
use Illuminate\Queue\Attributes\Delay;
use Illuminate\Queue\Attributes\Queue as OnQueue;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

// Confere, contra um Redis real, o que os atributos #[Connection],
// #[Queue] e #[Delay] fazem no Laravel 13.43. Eles existem no código,
// mas a documentação do 13.x não os menciona.
final class QueueRoutingAttributesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'redis']);

        config(['queue.connections.redis-long' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => 'long',
            'retry_after' => 960,
            'block_for' => null,
        ]]);

        Redis::connection()->flushdb();
    }

    public function test_connection_usa_a_queue_padrao_da_conexao(): void
    {
        dispatch(new OnLongConnection());

        $this->assertSame(1, Queue::connection('redis-long')
            ->pendingSize('long'));
        $this->assertSame(0, Queue::connection('redis')
            ->pendingSize('default'));
    }

    public function test_queue_escolhe_a_queue(): void
    {
        dispatch(new OnLongQueue());

        $this->assertSame(1, Queue::connection('redis')
            ->pendingSize('long'));
    }

    public function test_on_queue_no_dispatch_vence_o_atributo(): void
    {
        dispatch((new OnLongQueue())->onQueue('other'));

        $this->assertSame(1, Queue::connection('redis')
            ->pendingSize('other'));
        $this->assertSame(0, Queue::connection('redis')
            ->pendingSize('long'));
    }

    public function test_on_connection_no_dispatch_vence_o_atributo(): void
    {
        dispatch((new OnLongConnection())->onConnection('redis'));

        $this->assertSame(1, Queue::connection('redis')
            ->pendingSize('default'));
        $this->assertSame(0, Queue::connection('redis-long')
            ->pendingSize('long'));
    }

    public function test_delay_no_dispatch_vence_o_atributo(): void
    {
        dispatch((new Delayed())->delay(5));

        // o score do sorted set de atrasados é a hora de liberação
        $scores = Redis::connection()->command('zrange', [
            'queues:default:delayed', 0, -1, 'WITHSCORES',
        ]);
        $availableAt = (int) reset($scores);

        $this->assertEqualsWithDelta(time() + 5, $availableAt, 1);
    }

    public function test_delay_atrasa_o_job(): void
    {
        dispatch(new Delayed());

        $redis = Queue::connection('redis');
        $this->assertSame(0, $redis->pendingSize('default'));
        $this->assertSame(1, $redis->delayedSize('default'));
    }
}

#[Connection('redis-long')]
final class OnLongConnection implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}

#[OnQueue('long')]
final class OnLongQueue implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}

#[Delay(30)]
final class Delayed implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}
