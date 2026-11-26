<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Redis;

// Caixa de saída de mentira: guarda no Redis o que a app "enviou".
final class Mailbox
{
    public static function send(string $to, string $subject): void
    {
        Redis::rpush("mailbox:{$to}", $subject);
    }

    /** @return list<string> */
    public static function sentTo(string $to): array
    {
        return Redis::lrange("mailbox:{$to}", 0, -1);
    }
}
