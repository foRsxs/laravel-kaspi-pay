<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kaspi_pay_operations', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 191)->unique();
            $table->string('type', 16);
            $table->string('amount', 16);
            $table->string('currency', 3)->default('KZT');
            $table->string('operation_id', 64)->nullable()->unique();
            $table->string('status', 24)->default('review');
            $table->string('bank_status', 100)->nullable();
            $table->string('write_action', 24)->nullable();
            $table->string('refund_status', 24)->nullable();
            $table->string('cancel_status', 24)->nullable();
            $table->string('last_error', 64)->nullable();
            $table->text('phone')->nullable();
            $table->text('comment')->nullable();
            $table->text('payment_url')->nullable();
            $table->text('qr_url')->nullable();
            $table->text('receipt_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('next_poll_at')->nullable()->index();
            $table->unsignedInteger('poll_failures')->default(0);
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
            $table->index(['status', 'next_poll_at']);
        });
        Schema::create('kaspi_pay_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('operation_id')->index();
            $table->unsignedInteger('version');
            $table->text('payload');
            $table->timestamp('available_at')->index();
            $table->timestamp('delivered_at')->nullable();
            $table->unique(['operation_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kaspi_pay_events');
        Schema::dropIfExists('kaspi_pay_operations');
    }
};
