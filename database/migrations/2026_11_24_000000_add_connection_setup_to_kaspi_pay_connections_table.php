<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kaspi_pay_connections', function (Blueprint $table): void {
            $table->string('setup_id', 64)->nullable();
            $table->string('setup_owner', 64)->nullable();
            $table->string('setup_state', 16)->nullable();
            $table->text('setup_challenge')->nullable();
            $table->timestamp('setup_expires_at')->nullable();
            $table->timestamp('last_poll_completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kaspi_pay_connections', function (Blueprint $table): void {
            $table->dropColumn(['setup_id', 'setup_owner', 'setup_state', 'setup_challenge', 'setup_expires_at', 'last_poll_completed_at']);
        });
    }
};
