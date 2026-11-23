<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kaspi_pay_connections', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->text('identity')->nullable();
            $table->text('session')->nullable();
            $table->text('account')->nullable();
            $table->uuid('generation')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kaspi_pay_connections');
    }
};
