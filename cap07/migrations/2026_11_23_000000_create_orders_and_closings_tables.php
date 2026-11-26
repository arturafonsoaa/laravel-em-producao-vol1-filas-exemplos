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
            $table->string('email')->default('cliente@example.com');
            $table->string('invoice_status')->default('pending');
            $table->string('invoice_number')->nullable();
            $table->timestamps();
        });

        Schema::create('monthly_closings', function (Blueprint $table): void {
            $table->id();
            $table->string('month');
            $table->string('status')->default('processing');
            $table->string('batch_id')->nullable();
            $table->unsignedInteger('missing')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_closings');
        Schema::dropIfExists('orders');
    }
};
