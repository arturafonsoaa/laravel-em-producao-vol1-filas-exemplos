<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Customer;
use App\Services\LoyaltyApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Middleware\WithoutOverlapping;

// credita uma vez por dia os pontos do dia anterior
#[Tries(3)]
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
            new WithoutOverlapping($this->customer->id)
                ->releaseAfter(10),
        ];
    }

    public function handle(LoyaltyApi $api): void
    {
        if ($this->customer->points_synced_on?->isToday()) {
            return;
        }

        $api->credit($this->customer, $this->points);

        $this->customer->update(['points_synced_on' => today()]);
    }
}
