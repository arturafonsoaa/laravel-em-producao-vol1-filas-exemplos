<?php

declare(strict_types=1);

namespace App\Services;

// Seção 9.1: o cliente (tenant) do job que está rodando. Registrado
// como scoped no AppServiceProvider, para o worker descartá-lo entre
// um job e o seguinte.
final class TenantContext
{
    private ?int $tenantId = null;

    public function set(int $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function id(): ?int
    {
        return $this->tenantId;
    }
}
