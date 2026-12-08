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
            $table->uuid('expiry_notified_generation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kaspi_pay_connections', function (Blueprint $table): void {
            $table->dropColumn('expiry_notified_generation');
        });
    }
};
