<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\NewsletterMail;
use App\Models\NewsletterIssue;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Mail;

final class NewsletterMailer
{
    public function send(
        NewsletterIssue $issue,
        Subscriber $subscriber,
    ): void {
        Mail::to($subscriber->email)
            ->send(new NewsletterMail($issue, $subscriber));
    }
}
