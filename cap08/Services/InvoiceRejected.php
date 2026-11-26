<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

// Erro permanente da API de notas: repetir não resolve.
final class InvoiceRejected extends RuntimeException
{
}
