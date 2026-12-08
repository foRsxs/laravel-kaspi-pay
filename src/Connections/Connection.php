<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

use Illuminate\Database\Eloquent\Model;

class Connection extends Model
{
    protected $table = 'kaspi_pay_connections';

    protected $guarded = [];

    protected $hidden = [
        'identity', 'session', 'account', 'setup_id', 'setup_owner', 'setup_state', 'setup_challenge', 'setup_expires_at',
        'notification_recipients', 'notification_smtp',
    ];

    protected $casts = [
        'identity' => 'encrypted:array',
        'session' => 'encrypted:array',
        'account' => 'encrypted:array',
        'is_active' => 'boolean',
        'verified_at' => 'datetime',
        'setup_challenge' => 'encrypted:array',
        'setup_expires_at' => 'datetime',
        'last_poll_completed_at' => 'datetime',
        'notification_recipients' => 'encrypted:array',
        'notification_smtp' => 'encrypted:array',
    ];
}
