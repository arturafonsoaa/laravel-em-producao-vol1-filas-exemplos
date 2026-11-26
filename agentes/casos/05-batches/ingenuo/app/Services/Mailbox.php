<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Mail;

final class Mailbox
{
    public static function send(string $to, string $subject): void
    {
        Mail::raw($subject, fn ($m) => $m->to($to)->subject($subject));
    }
}
