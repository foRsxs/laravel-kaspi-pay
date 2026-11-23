<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Payments;

use Illuminate\Database\Eloquent\Model;

class Operation extends Model
{
    protected $table = 'kaspi_pay_operations';
    protected $guarded = [];
    protected $hidden = ['phone', 'comment'];
    protected $casts = [
        'phone' => 'encrypted', 'comment' => 'encrypted',
        'expires_at' => 'datetime', 'next_poll_at' => 'datetime',
        'poll_failures' => 'integer', 'version' => 'integer',
    ];
}
