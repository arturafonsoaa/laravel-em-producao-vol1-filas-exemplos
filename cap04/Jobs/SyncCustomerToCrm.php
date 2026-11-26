<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Customer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Http;
use Throwable;

// Exemplo do capítulo 4. O limitador "crm" é registrado no
// AppServiceProvider:
//
//   RateLimiter::for(
//       'crm',
//       fn (object $job): Limit => Limit::perMinute(60),
//   );
//
// A conta dos timeouts: HTTP (5 + 20 s) < job (30 s)
// < --timeout do worker (60 s) < retry_after (90 s).
#[Timeout(30)]
#[RetryFor(hours: 2)]
#[MaxExceptions(5)]
final class SyncCustomerToCrm implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $customerId,
    ) {}

    public function middleware(): array
    {
        return [
            new RateLimited('crm'),
            // 4xx é erro permanente e falha na hora; 408 e 409
            // são temporários e seguem para o retry, como o 5xx
            new FailOnException(
                fn (Throwable $e): bool =>
                    $e instanceof RequestException
                    && $e->response->clientError()
                    && ! in_array(
                        $e->response->status(),
                        [408, 409],
                        true,
                    ),
            ),
        ];
    }

    public function backoff(): array
    {
        // exponencial com jitter: cada job sorteia a sequência
        return array_map(
            fn (int $s): int => $s + random_int(0, $s),
            [10, 30, 90, 270],
        );
    }

    public function handle(): void
    {
        $customer = Customer::find($this->customerId);

        if ($customer === null) {
            // apagado depois do dispatch: repetir não traz de volta
            $this->fail("cliente {$this->customerId} não existe");

            return;
        }

        $response = Http::baseUrl(config('services.crm.url'))
            ->withToken(config('services.crm.token'))
            ->connectTimeout(5)
            ->timeout(20)
            ->put("customers/{$customer->id}", $customer->only([
                'name', 'email', 'phone',
            ]));

        if ($response->tooManyRequests()) {
            // a API disse quando voltar; 60 s se não disse
            $this->release(
                (int) $response->header('Retry-After') ?: 60,
            );

            return;
        }

        $response->throw();
    }
}
