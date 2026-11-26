<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Customer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Http;

#[Tries(3)]
final class SyncCustomerToCrm implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $customerId,
    ) {}

    public function middleware(): array
    {
        return [new RateLimited('crm')];
    }

    public function handle(): void
    {
        $customer = Customer::findOrFail($this->customerId);

        $response = Http::baseUrl(config('services.crm.url'))
            ->withToken(config('services.crm.token'))
            ->put("customers/{$customer->id}", $customer->only([
                'name', 'email', 'phone',
            ]));

        if ($response->tooManyRequests()) {
            $this->release(60);

            return;
        }

        $response->throw();
    }
}
