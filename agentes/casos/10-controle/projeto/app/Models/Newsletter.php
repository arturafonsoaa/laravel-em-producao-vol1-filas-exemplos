<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\NewsletterStatus;
use Illuminate\Database\Eloquent\Model;

final class Newsletter extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => NewsletterStatus::class,
            'sent_at' => 'datetime',
        ];
    }
}
