<?php

declare(strict_types=1);

namespace App\Observers;

use App\Jobs\SyncCustomerToCrm;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

final class UserObserver implements ShouldHandleEventsAfterCommit
{
    public function saved(User $user): void
    {
        if ($user->wasChanged(['name', 'email'])) {
            SyncCustomerToCrm::dispatch($user);
        }
    }
}
