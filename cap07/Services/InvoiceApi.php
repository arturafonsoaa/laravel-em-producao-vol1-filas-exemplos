<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Redis;

// API de notas fiscais de mentira, a mesma do capítulo 6. Guarda as
// notas emitidas no Redis, fora do banco da app. Aqui a recusa é por
// pedido: o script marca um pedido com cadastro incompleto.
final class InvoiceApi
{
    public function issue(Order $order, string $series): string
    {
        if (Redis::sismember('invoice-api:reject', $order->id)) {
            throw new InvoiceRejected('cadastro incompleto');
        }

        // a emissão leva um tempo
        usleep((int) config('services.invoice_api.delay_ms', 500) * 1000);

        $n = Redis::rpush("invoice-api:issued:{$order->id}", 'nf');

        return "NF-{$series}-{$order->id}-{$n}";
    }

    // Marca o pedido como recusado, ou libera de novo.
    public static function reject(Order $order, bool $reject = true): void
    {
        $reject
            ? Redis::sadd('invoice-api:reject', $order->id)
            : Redis::srem('invoice-api:reject', $order->id);
    }

    // Quantas notas a API emitiu para o pedido.
    public static function issuedFor(Order $order): int
    {
        return (int) Redis::llen("invoice-api:issued:{$order->id}");
    }
}
