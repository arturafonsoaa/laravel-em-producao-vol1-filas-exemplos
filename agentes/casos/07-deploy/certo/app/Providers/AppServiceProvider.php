<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\TenantContext;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // o cliente (tenant) da requisição ou do job atual; scoped: o
        // worker descarta a instância entre um job e o seguinte
        $this->app->scoped(TenantContext::class);
    }
}
