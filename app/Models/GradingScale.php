<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GradingScale extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['min_score' => 'float', 'max_score' => 'float', 'grade_point' => 'float'];

    public const DEFAULT_BANDS = [
        [70, 100, 'A', 5], [60, 69.99, 'B', 4], [50, 59.99, 'C', 3],
        [45, 49.99, 'D', 2], [40, 44.99, 'E', 1], [0, 39.99, 'F', 0],
    ];
}
