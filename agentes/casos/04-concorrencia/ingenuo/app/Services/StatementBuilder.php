<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Customer;

final class StatementBuilder
{
    // recalcula o extrato do cliente a partir dos pedidos e grava em
    // customer_statements
    public function rebuild(Customer $customer): void
    {
        // ...
    }
}
