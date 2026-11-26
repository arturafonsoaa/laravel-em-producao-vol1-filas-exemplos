<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ChargeOrder;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ChargeOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_charges_the_order(): void
    {
        Http::fake([
            '*/charges' => Http::response(['id' => 'ch_1'], 201),
        ]);

        $order = Order::create([
            'customer_id' => 1,
            'total_cents' => 5000,
        ]);

        ChargeOrder::dispatchSync($order);

        Http::assertSentCount(1);
        $this->assertSame('charged', $order->fresh()->charge_status);
    }
}
