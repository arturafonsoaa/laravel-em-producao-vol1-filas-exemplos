<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\GenerateSalesReport;
use App\Jobs\NotifyOrderShipped;
use App\Jobs\SendOrderConfirmation;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

// Confere o Queue::route() do QueueRoutingServiceProvider contra um
// Redis real: cada job cai na queue da rota; o que não tem rota fica
// na queue padrão da conexão.
final class QueueRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'redis']);
        Redis::connection()->flushdb();
    }

    public function test_cada_job_vai_para_a_queue_da_rota(): void
    {
        NotifyOrderShipped::dispatch(1);
        GenerateSalesReport::dispatch('2026-11');
        SendOrderConfirmation::dispatch(1);

        $this->assertSame(1, Queue::size('emails'));
        $this->assertSame(1, Queue::size('reports'));
        $this->assertSame(1, Queue::size('default'));
    }

    public function test_o_dispatch_vence_a_rota(): void
    {
        NotifyOrderShipped::dispatch(1)->onQueue('urgent');

        $this->assertSame(1, Queue::size('urgent'));
        $this->assertSame(0, Queue::size('emails'));
    }
}
