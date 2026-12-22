<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassBand extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['min_cgpa' => 'float', 'max_cgpa' => 'float'];

    public static function labelFor(float $cgpa): ?string
    {
        foreach (static::orderByDesc('min_cgpa')->get() as $b) {
            if ($cgpa >= $b->min_cgpa && $cgpa <= $b->max_cgpa + 0.0001) {
                return $b->label;
            }
        }

        return null;
    }
}
