<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendNewsletter;
use App\Models\Newsletter;
use Illuminate\Console\Command;

final class SendNewsletterCommand extends Command
{
    protected $signature = 'newsletter:send {newsletter : ID da newsletter}';

    protected $description = 'Dispara o envio de uma newsletter para todos os assinantes ativos';

    public function handle(): int
    {
        $newsletter = Newsletter::query()->findOrFail($this->argument('newsletter'));

        SendNewsletter::dispatch($newsletter);

        $this->info("Newsletter #{$newsletter->id} enfileirada.");

        return self::SUCCESS;
    }
}
