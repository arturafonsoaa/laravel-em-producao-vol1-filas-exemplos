<?php

declare(strict_types=1);

use App\Jobs\SyncCustomerToCrm;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Rede de segurança do sync com o CRM: pega quem nunca foi sincronizado, quem mudou
// sem passar pelo observer (update em massa) e quem teve job que esgotou as tentativas.
// O ShouldBeUniqueUntilProcessing do job evita duplicar o que já está na fila.
Schedule::call(function (): void {
    User::query()
        ->where(fn ($q) => $q->whereNull('crm_synced_at')->orWhereColumn('updated_at', '>', 'crm_synced_at'))
        ->chunkById(200, function (Collection $users): void {
            $users->each(fn (User $user) => SyncCustomerToCrm::dispatch($user));
        });
})->name('crm-sync-pending')->hourly()->onOneServer()->withoutOverlapping();
