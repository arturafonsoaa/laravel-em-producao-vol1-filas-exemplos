<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id');
            $table->unsignedInteger('total_cents');
            $table->string('charge_status')->default('pending');
            // só muda quando alguém reconcilia um 500 e decide cobrar
            // de novo: a nova cobrança ganha uma chave nova
            $table->unsignedSmallInteger('charge_retries')->default(0);
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->string('sku');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('price_cents');
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained();
            // a guarda: uma linha por chave, mesmo com dois workers
            $table->string('idempotency_key')->unique();
            $table->unsignedInteger('amount_cents');
            $table->string('status')->default('pending');
            $table->string('gateway_charge_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
