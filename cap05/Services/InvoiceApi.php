<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;

// API de notas fiscais de mentira. A de verdade passou a exigir a
// série; sem ela, rejeita a nota. É esse o bug que o deploy corrige
// em ../versoes/.
final class InvoiceApi
{
    public function issue(Order $order, ?string $series = null): string
    {
        if ($series === null) {
            throw new InvoiceRejected('série obrigatória');
        }

        return "NF-{$series}-{$order->id}";
    }
}
