<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\ChargeOrder;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CheckoutController
{
    public function __invoke(Request $request): JsonResponse
    {
        $order = DB::transaction(function () use ($request): Order {
            $order = Order::create([
                'customer_id' => $request->user()->id,
                'total_cents' => $request->integer('total_cents'),
            ]);

            $order->items()->createMany($request->input('items'));

            ChargeOrder::dispatch($order);

            return $order;
        });

        return response()->json(['id' => $order->id], 201);
    }
}
