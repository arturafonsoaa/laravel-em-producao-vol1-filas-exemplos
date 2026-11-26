<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;

final class SyncCustomerToCrm implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // RateLimited/WithoutOverlapping fazem release(); limite por tempo e por exceções, não por $tries.
    public int $tries = 0;

    public int $maxExceptions = 5;

    public int $timeout = 45;

    public int $uniqueFor = 300;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public User $user)
    {
        $this->onQueue('crm');
    }

    public function uniqueId(): string
    {
        return (string) $this->user->getKey();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60, 300, 900];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(12);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            new RateLimited('crm'),
            new WithoutOverlapping((string) $this->user->getKey())->releaseAfter(30)->expireAfter(120),
        ];
    }

    public function handle(): void
    {
        // Marcado antes de ler/enviar: edições feitas durante o sync ficam com updated_at > crm_synced_at
        // e entram no próximo ciclo.
        $startedAt = now();

        $user = $this->user;
        $http = $this->client();

        $payload = [
            'external_id' => (string) $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
        ];

        $response = $user->crm_id
            ? $http->put("/contacts/{$user->crm_id}", $payload)
            : $http->post('/contacts', $payload);

        // Contato removido no CRM: recria.
        if ($user->crm_id && $response->status() === 404) {
            $response = $http->post('/contacts', $payload);
        }

        if ($response->status() === 429) {
            $this->release((int) $response->header('Retry-After') ?: 60);

            return;
        }

        // 4xx (exceto 408/429): payload inválido, retentar não resolve.
        if ($response->clientError() && $response->status() !== 408) {
            $this->fail($response->toException());

            return;
        }

        $response->throw();

        // saveQuietly + timestamps desligados: não dispara observers (evita loop de sync)
        // nem mexe em updated_at.
        $user->forceFill([
            'crm_id' => $response->json('id') ?? $user->crm_id,
            'crm_synced_at' => $startedAt,
        ])->saveQuietly(['timestamps' => false]);
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(config('services.crm.url'))
            ->withToken(config('services.crm.token'))
            ->acceptJson()
            ->timeout(20);
    }
}
