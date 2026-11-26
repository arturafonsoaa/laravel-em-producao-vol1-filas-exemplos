<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\TenantContext;
use Illuminate\Support\ServiceProvider;

// Só para os testes: ajustes que o PHPUnit passa por variável de
// ambiente aos workers, que rodam em outro processo.
final class ProbeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (env('CAP09_SINGLETON')) {
            // a versão errada da seção 9.1. Num nome à parte: um
            // singleton() por cima do scoped() do AppServiceProvider
            // continua na lista de scoped e seria zerado do mesmo jeito
            $this->app->singleton(
                'probe.tenant',
                fn () => new TenantContext(),
            );
        }

        if (($delay = env('CAP09_DELAY_MS')) !== null) {
            config(['services.newsletter.delay_ms' => (int) $delay]);
        }
    }
}
