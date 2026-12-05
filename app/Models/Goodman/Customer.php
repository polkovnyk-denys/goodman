<?php

declare(strict_types=1);

namespace App\Models\Goodman;

use Illuminate\Database\Eloquent\Model;

final class Customer extends Model
{
    protected $table = 'goodman_subscribers';

    protected $primaryKey = 'user_id';

    protected $visible = ['user_id', 'lang', 'started_at'];

    public $incrementing = false;

    public $timestamps = false;
}
