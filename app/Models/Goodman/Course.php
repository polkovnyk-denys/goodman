<?php

declare(strict_types=1);

namespace App\Models\Goodman;

use Illuminate\Database\Eloquent\Model;

final class Course extends Model
{
    protected $table = 'goodman_courses';

    protected $visible = ['id', 'title', 'description', 'stars', 'days', 'published'];

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['published' => 'boolean'];
    }
}
