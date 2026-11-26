<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\TenantContext;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // seção 9.1: scoped, e não singleton. O worker descarta as
        // instâncias scoped antes de cada job.
        $this->app->scoped(TenantContext::class);
    }
}
