<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Payments;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Refund extends Model
{
    protected $table = 'kaspi_pay_refunds';
    protected $guarded = [];
    protected $hidden = ['amount_minor'];
    protected $appends = ['amount'];
    protected $casts = ['amount_minor' => 'integer'];

    public function getAmountAttribute(): string
    {
        return Amount::fromMinor($this->amount_minor);
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(Operation::class);
    }
}
