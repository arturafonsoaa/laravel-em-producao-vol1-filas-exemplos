<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Customer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Connection;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Facades\Storage;

// Exemplo de #[FailOnTimeout] do capítulo 4. A exportação cresce
// com os dados do cliente: se estourou o tempo uma vez, a próxima
// tentativa estoura de novo. Vai direto para failed_jobs.
// Com 120 s de timeout, roda na conexão de jobs longos
// (retry_after 960).
#[Connection('redis-long')]
#[Timeout(120)]
#[FailOnTimeout]
final class ExportCustomerData implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $customerId,
    ) {}

    public function handle(): void
    {
        $customer = Customer::findOrFail($this->customerId);

        Storage::put(
            "exports/customer-{$customer->id}.json",
            $customer->toJson(JSON_PRETTY_PRINT),
        );
    }
}
