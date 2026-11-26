<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case PaymentDeclined = 'payment_declined';
    // Erro de infraestrutura/gateway: o resultado da cobrança é incerto, precisa de conferência.
    case PaymentError = 'payment_error';
}
