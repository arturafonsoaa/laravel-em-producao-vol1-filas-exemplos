<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

final class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        // aviso de espera longa (LongWaitDetected) para o time
        Horizon::routeMailNotificationsTo(config('services.ops.mail'));
    }

    protected function gate(): void
    {
        Gate::define('viewHorizon', fn ($user = null) => in_array(
            optional($user)->email,
            config('services.ops.horizon_users', []),
        ));
    }
}
