<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ChargeOrder;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ChargeOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_lost_response_does_not_charge_twice(): void
    {
        // a primeira resposta se perde depois de o gateway cobrar
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('resposta perdida');
            }

            return Http::response(['id' => 'ch_1'], 201);
        });

        $order = Order::create([
            'customer_id' => 1,
            'total_cents' => 5000,
        ]);

        try {
            (new ChargeOrder($order))->handle();
        } catch (ConnectionException) {
            // o worker devolveria o job à fila
        }

        (new ChargeOrder($order->fresh()))->handle();

        $keys = collect(Http::recorded())
            ->map(fn (array $r) => $r[0]->header('Idempotency-Key')[0])
            ->unique();

        $this->assertSame(["order-{$order->id}-charge"], $keys->values()->all());
        $this->assertSame(1, Payment::count());
        $this->assertSame('charged', $order->fresh()->charge_status);
    }
}
