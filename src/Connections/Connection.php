<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

use Illuminate\Database\Eloquent\Model;

class Connection extends Model
{
    protected $table = 'kaspi_pay_connections';

    protected $guarded = [];

    protected $hidden = ['identity', 'session', 'account'];

    protected $casts = [
        'identity' => 'encrypted:array',
        'session' => 'encrypted:array',
        'account' => 'encrypted:array',
        'is_active' => 'boolean',
        'verified_at' => 'datetime',
    ];
}
