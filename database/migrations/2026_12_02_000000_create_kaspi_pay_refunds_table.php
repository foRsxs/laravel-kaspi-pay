<?php

declare(strict_types=1);

use Forsxs\KaspiPay\Payments\Amount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kaspi_pay_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('operation_id')->constrained('kaspi_pay_operations')->restrictOnDelete();
            $table->string('reference', 191);
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 24);
            $table->string('last_error', 64)->nullable();
            $table->timestamps();
            $table->unique(['operation_id', 'reference']);
            $table->index(['operation_id', 'status']);
        });

        // Import the old single full-refund outcome, including interrupted reservations.
        DB::table('kaspi_pay_operations')->where(function ($query): void {
            $query->whereIn('refund_status', ['refunded', 'failed', 'review'])->orWhere('write_action', 'refund');
        })->orderBy('id')->chunkById(100, function ($operations): void {
            foreach ($operations as $operation) {
                $status = $operation->refund_status === 'refunded' ? 'refunded'
                    : ($operation->refund_status === 'review' || $operation->write_action === 'refund' ? 'review' : 'failed');
                DB::table('kaspi_pay_refunds')->insert([
                    'operation_id' => $operation->id,
                    'reference' => 'legacy-full-refund',
                    'amount_minor' => Amount::toMinor($operation->amount),
                    'status' => $status,
                    'last_error' => $operation->last_error,
                    'created_at' => $operation->updated_at,
                    'updated_at' => $operation->updated_at,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Preserve a safe legacy aggregate before discarding individual attempts.
        DB::table('kaspi_pay_refunds')->select('operation_id')->distinct()->orderBy('operation_id')
            ->chunk(100, function ($rows): void {
                foreach ($rows as $row) {
                    $attempts = DB::table('kaspi_pay_refunds')->where('operation_id', $row->operation_id);
                    $refunded = (int) (clone $attempts)->where('status', 'refunded')->sum('amount_minor');
                    $pending = (clone $attempts)->where('status', 'review')->exists();
                    $amount = DB::table('kaspi_pay_operations')->where('id', $row->operation_id)->value('amount');
                    if ($amount === null) {
                        continue;
                    }
                    $full = $refunded >= Amount::toMinor($amount);
                    $review = $pending || ($refunded > 0 && !$full);
                    DB::table('kaspi_pay_operations')->where('id', $row->operation_id)->update([
                        'refund_status' => $review ? 'review' : ($full ? 'refunded' : 'failed'),
                        'write_action' => $review ? 'refund' : null,
                    ]);
                }
            });
        Schema::dropIfExists('kaspi_pay_refunds');
    }
};
