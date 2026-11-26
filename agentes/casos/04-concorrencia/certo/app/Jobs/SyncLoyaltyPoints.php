<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Customer;
use App\Services\LoyaltyApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Middleware\WithoutOverlapping;

// credita uma vez por dia os pontos do dia anterior
#[RetryFor(minutes: 30)]
#[MaxExceptions(3)]
#[Timeout(30)]
#[Backoff([10, 60])]
final class SyncLoyaltyPoints implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Customer $customer,
        public readonly int $points,
    ) {}

    public function middleware(): array
    {
        return [
            // um job por cliente; o lock expira se o worker morrer
            new WithoutOverlapping($this->customer->id)
                ->releaseAfter(10)
                ->expireAfter(60),
        ];
    }

    public function handle(LoyaltyApi $api): void
    {
        // o cliente foi lido antes do lock; relê dentro dele
        $this->customer->refresh();

        if ($this->customer->points_synced_on?->isToday()) {
            return;
        }

        $api->credit($this->customer, $this->points);

        $this->customer->update(['points_synced_on' => today()]);
    }
}
