<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;

// a API da prefeitura não aceita chave de idempotência
final class InvoiceApi
{
    public function issue(Order $order, string $series): string
    {
        $response = Http::baseUrl(config('services.invoices.url'))
            ->withToken(config('services.invoices.token'))
            ->connectTimeout(5)
            ->timeout(20)
            ->post('invoices', [
                'series' => $series,
                'order' => $order->id,
                'total' => $order->total_cents,
            ]);

        if ($response->unprocessableEntity()) {
            throw new InvoiceRejected($response->json('message'));
        }

        return $response->throw()->json('number');
    }
}
