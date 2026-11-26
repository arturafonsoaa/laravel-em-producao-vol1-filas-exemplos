<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscribers', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
        });

        Schema::create('newsletter_issues', function (Blueprint $table): void {
            $table->id();
            $table->string('subject');
            // seção 9.3: até onde o envio chegou
            $table->unsignedBigInteger('last_subscriber_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        // o "e-mail" enviado: uma linha por envio, sem índice único, para
        // a duplicação aparecer
        Schema::create('deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('newsletter_issue_id');
            $table->foreignId('subscriber_id');
            $table->integer('worker_pid');
            $table->timestamp('created_at');
        });
    }
};
