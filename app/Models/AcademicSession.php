<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademicSession extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = ['is_current' => 'boolean'];

    public static function current(): ?self
    {
        return static::where('is_current', true)->first()
            ?? static::where('status', 'open')->orderByDesc('start_year')->first();
    }

    public static function byYear(int $year): ?self
    {
        return static::where('start_year', $year)->first();
    }

    public function next(): ?self
    {
        return static::byYear($this->start_year + 1);
    }

    public function previous(): ?self
    {
        return static::byYear($this->start_year - 1);
    }

    public function windows()
    {
        return $this->hasMany(SemesterWindow::class);
    }

    public function gradingScales()
    {
        return $this->hasMany(GradingScale::class)->orderByDesc('min_score');
    }

    public function signatories()
    {
        return $this->hasMany(Signatory::class)->orderBy('sort');
    }

    public static function nameFor(int $startYear): string
    {
        return $startYear.'/'.($startYear + 1);
    }
}
