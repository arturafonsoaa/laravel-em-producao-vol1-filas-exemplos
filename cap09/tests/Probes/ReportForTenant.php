<?php

declare(strict_types=1);

namespace App\Jobs\Probes;

use App\Services\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Redis;

// Só para os testes: um job de cliente define o tenant; um job sem
// cliente (tenantId null) não define nada e registra o tenant que
// encontrou.
final class ReportForTenant implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ?int $tenantId,
    ) {}

    public function handle(TenantContext $tenant): void
    {
        if (app()->bound('probe.tenant')) {
            $tenant = app('probe.tenant');
        }

        if ($this->tenantId !== null) {
            $tenant->set($this->tenantId);
        }

        Redis::rpush(
            'probe:tenant',
            ($this->tenantId ?? 'sem') . '=' . ($tenant->id() ?? 'null'),
        );
    }
}
