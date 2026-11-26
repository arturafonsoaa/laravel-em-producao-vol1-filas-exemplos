<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Customer;
use App\Services\StatementBuilder;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;

// despachado a cada pedido pago; o unique evita recalcular o mesmo
// extrato várias vezes em sequência. O recálculo só lê pedidos e
// regrava o extrato, então rodar duas vezes não estraga nada.
#[Tries(3)]
#[UniqueFor(600)]
final class RefreshCustomerStatement implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public function __construct(
        public readonly Customer $customer,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->customer->id;
    }

    public function handle(StatementBuilder $builder): void
    {
        $builder->rebuild($this->customer);
    }
}
