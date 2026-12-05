<?php

declare(strict_types=1);

namespace App\Models\Goodman;

use Illuminate\Database\Eloquent\Model;

final class ExternalOrder extends Model
{
    protected $table = 'goodman_external_orders';

    protected $visible = ['id', 'course_id', 'course_title', 'days', 'cents', 'currency', 'provider',
        'state', 'created_at', 'paid_at', 'claimed_by', 'claimed_at'];

    public $incrementing = false;

    public $timestamps = false;
}
