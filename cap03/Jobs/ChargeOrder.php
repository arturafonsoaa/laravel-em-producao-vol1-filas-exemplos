<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Cobra um pedido uma vez só, mesmo que o job rode de novo: depois de
// uma resposta perdida, de um worker morto, de um queue:retry ou de
// um segundo dispatch do mesmo pedido. A versão ingênua está em
// ../versoes/ChargeOrder.v1.php.
#[Tries(3)]
#[Backoff(10)]
#[Timeout(30)]
final class ChargeOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(
        #[WithoutRelations]
        public readonly Order $order,
    ) {}

    public function handle(): void
    {
        // a chave vem do pedido e fica no banco antes da cobrança;
        // o índice único garante uma linha por chave
        $payment = Payment::firstOrCreate(
            ['idempotency_key' => $this->chargeKey()],
            [
                'order_id' => $this->order->id,
                'amount_cents' => $this->order->total_cents,
            ],
        );

        if ($payment->status === 'succeeded') {
            return;
        }

        // mesma chave, mesmo valor: o gateway devolve a cobrança
        // da primeira vez em vez de cobrar de novo
        $charge = Http::baseUrl(config('services.gateway.url'))
            ->withHeaders([
                'Idempotency-Key' => $payment->idempotency_key,
            ])
            ->connectTimeout(5)
            ->timeout(20)
            ->post('charges', [
                'amount' => $payment->amount_cents,
                'reference' => "order-{$this->order->id}",
            ])
            ->throw()
            ->json();

        DB::transaction(function () use ($payment, $charge): void {
            $payment->update([
                'status' => 'succeeded',
                'gateway_charge_id' => $charge['id'],
            ]);
            $this->order->update(['charge_status' => 'charged']);
        });
    }

    // order-7-charge na primeira cobrança. Depois de um 500, a mesma
    // chave devolve o mesmo 500; se o gateway não cobrou, quem
    // reconcilia soma 1 em charge_retries e a chave vira
    // order-7-charge-retry-1
    private function chargeKey(): string
    {
        $key = "order-{$this->order->id}-charge";
        $retries = $this->order->charge_retries;

        // 0 até alguém decidir cobrar de novo depois de um 500
        return $retries ? "{$key}-retry-{$retries}" : $key;
    }
}
