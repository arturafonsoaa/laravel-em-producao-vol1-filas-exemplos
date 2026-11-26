<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NewsletterIssue;
use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;

// Envio de mentira: espera o tempo de um envio de verdade e grava uma
// linha em deliveries, com o PID do worker que enviou. Um sinal
// interrompe o usleep(); o laço retoma a espera.
final class NewsletterMailer
{
    public function send(
        NewsletterIssue $issue,
        Subscriber $subscriber,
    ): void {
        $until = microtime(true)
            + config('services.newsletter.delay_ms', 1000) / 1000;
        while (($left = $until - microtime(true)) > 0) {
            usleep((int) ($left * 1_000_000));
        }

        DB::table('deliveries')->insert([
            'newsletter_issue_id' => $issue->id,
            'subscriber_id' => $subscriber->id,
            'worker_pid' => getmypid(),
            'created_at' => now(),
        ]);
    }
}
