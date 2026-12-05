<?php

declare(strict_types=1);

namespace App\Models\Goodman;

use Illuminate\Database\Eloquent\Model;

final class Store extends Model
{
    protected $table = 'goodman_stores';

    public $incrementing = false;

    public $timestamps = false;
}
