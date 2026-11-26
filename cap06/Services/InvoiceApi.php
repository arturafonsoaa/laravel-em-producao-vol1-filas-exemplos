<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Redis;

// API de notas fiscais de mentira. Guarda as notas emitidas no Redis,
// fora do banco da app: é o "lado de lá" da emissão. Como muita API
// de nota, não aceita chave de idempotência: cada chamada emite uma
// nota nova.
final class InvoiceApi
{
    public function issue(Order $order, string $series): string
    {
        // o script liga a recusa para mandar o job a failed_jobs
        if (Redis::get('invoice-api:reject')) {
            throw new InvoiceRejected('cadastro incompleto');
        }

        // a emissão leva alguns segundos
        sleep((int) config('services.invoice_api.delay', 3));

        $n = Redis::rpush("invoice-api:issued:{$order->id}", 'nf');

        return "NF-{$series}-{$order->id}-{$n}";
    }

    // Quantas notas a API emitiu para o pedido.
    public static function issuedFor(Order $order): int
    {
        return (int) Redis::llen("invoice-api:issued:{$order->id}");
    }
}
