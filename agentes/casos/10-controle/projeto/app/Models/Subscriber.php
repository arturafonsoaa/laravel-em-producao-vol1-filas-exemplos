<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class Subscriber extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['unsubscribed_at' => 'datetime'];
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('unsubscribed_at');
    }
}
