<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Payments;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Operation extends Model
{
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function refundedAmount(): string
    {
        return Amount::fromMinor($this->refundedMinor());
    }

    public function remainingRefundAmount(): string
    {
        return Amount::fromMinor($this->remainingRefundMinor());
    }

    public function canRefund(): bool
    {
        if ($this->status !== 'paid' || !$this->operation_id || $this->write_action !== null
            || in_array($this->refund_status, ['review', 'refunded'], true)) {
            return false;
        }
        $pending = array_key_exists('refund_pending', $this->getAttributes())
            ? (bool) $this->refund_pending
            : $this->refunds()->where('status', 'review')->exists();

        return !$pending && $this->remainingRefundMinor() > 0;
    }

    private function refundedMinor(): int
    {
        return array_key_exists('refunded_minor', $this->getAttributes())
            ? (int) $this->refunded_minor
            : (int) $this->refunds()->where('status', 'refunded')->sum('amount_minor');
    }

    private function remainingRefundMinor(): int
    {
        return max(0, Amount::toMinor($this->amount) - $this->refundedMinor());
    }

    protected $table = 'kaspi_pay_operations';
    protected $guarded = [];
    protected $hidden = ['phone', 'comment'];
    protected $casts = [
        'refunded_minor' => 'integer', 'refund_pending' => 'boolean',
        'phone' => 'encrypted', 'comment' => 'encrypted',
        'expires_at' => 'datetime', 'next_poll_at' => 'datetime',
        'poll_failures' => 'integer', 'version' => 'integer',
    ];
}
