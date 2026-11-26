<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class ChargeOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    // Timeout do HTTP é 20s; o do job precisa ficar abaixo do retry_after da fila (90s).
    public int $timeout = 45;

    public bool $failOnTimeout = true;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Order $order)
    {
        $this->onQueue('payments')->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            new WithoutOverlapping("charge-order-{$this->order->id}")
                ->releaseAfter(30)
                ->expireAfter(120),
        ];
    }

    public function handle(): void
    {
        // Pode ter mudado enquanto o job esperava na fila ou no lock.
        $order = $this->order->fresh();

        if ($order === null || $order->status !== OrderStatus::Pending) {
            return;
        }

        $response = Http::baseUrl(config('services.payment_gateway.url'))
            ->withToken(config('services.payment_gateway.secret'))
            ->withHeaders(['Idempotency-Key' => "order-{$order->id}"])
            ->acceptJson()
            ->timeout(20)
            ->post('/charges', [
                'amount' => $order->total_cents,
                'currency' => $order->currency,
                'payment_method' => $order->payment_method_id,
                'description' => "Pedido #{$order->id}",
                'metadata' => ['order_id' => $order->id],
            ]);

        // Recusa do cartão / dados inválidos: retentar não adianta.
        if (in_array($response->status(), [402, 422], true)) {
            $order->forceFill([
                'status' => OrderStatus::PaymentDeclined,
                'failure_reason' => Str::limit((string) $response->json('message', 'Pagamento recusado'), 250),
            ])->save();

            return;
        }

        // 5xx, 429, 401 etc.: lança e deixa o retry/backoff agir.
        $response->throw();

        $order->forceFill([
            'status' => OrderStatus::Paid,
            'gateway_charge_id' => $response->json('id'),
            'paid_at' => now(),
            'failure_reason' => null,
        ])->save();
    }

    public function failed(Throwable $e): void
    {
        // Após timeout/5xx não dá para saber se o gateway cobrou. A Idempotency-Key permite
        // reprocessar com segurança depois de conferir no painel do gateway.
        Order::query()
            ->whereKey($this->order->getKey())
            ->where('status', OrderStatus::Pending->value)
            ->update([
                'status' => OrderStatus::PaymentError->value,
                'failure_reason' => Str::limit($e->getMessage(), 250),
            ]);

        Log::error('Falha ao cobrar pedido', ['order_id' => $this->order->getKey(), 'error' => $e->getMessage()]);
    }
}
