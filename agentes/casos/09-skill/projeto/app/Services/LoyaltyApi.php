<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\Http;

// programa de pontos do parceiro: cada POST soma os pontos de novo,
// e a API não tem chave de idempotência
final class LoyaltyApi
{
    public function credit(Customer $customer, int $points): void
    {
        Http::baseUrl(config('services.loyalty.url'))
            ->withToken(config('services.loyalty.token'))
            ->connectTimeout(5)
            ->timeout(15)
            ->post("members/{$customer->loyalty_id}/credits", [
                'points' => $points,
            ])
            ->throw();
    }
}
