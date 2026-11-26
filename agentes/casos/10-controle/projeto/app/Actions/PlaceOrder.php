<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\ChargeOrder;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class PlaceOrder
{
    public function handle(User $user, int $totalCents, string $paymentMethodId): Order
    {
        return DB::transaction(function () use ($user, $totalCents, $paymentMethodId): Order {
            $order = $user->orders()->create([
                'total_cents' => $totalCents,
                'payment_method_id' => $paymentMethodId,
            ]);

            // O job usa afterCommit(): só entra na fila depois do commit desta transação.
            ChargeOrder::dispatch($order);

            return $order;
        });
    }
}
