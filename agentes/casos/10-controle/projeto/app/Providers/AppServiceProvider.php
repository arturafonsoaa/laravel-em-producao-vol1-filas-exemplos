<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Cada job do lote envia ~100 e-mails: 20 jobs/min ≈ 2.000 e-mails/min.
        // Ajustar ao limite do provedor de SMTP/API.
        RateLimiter::for('newsletter', fn () => Limit::perMinute(20));

        // Limite de requisições do plano da API do CRM.
        RateLimiter::for('crm', fn () => Limit::perMinute(100));
    }
}
