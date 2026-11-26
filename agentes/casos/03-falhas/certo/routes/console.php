<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('orders:expire-carts')->hourly();

// uma semana: dá tempo de investigar a falha antes de o registro sumir
Schedule::command('queue:prune-failed --hours=168')->daily();
