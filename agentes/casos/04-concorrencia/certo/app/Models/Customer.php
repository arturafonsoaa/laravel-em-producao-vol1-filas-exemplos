<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Customer extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['points_synced_on' => 'date'];
    }
}
