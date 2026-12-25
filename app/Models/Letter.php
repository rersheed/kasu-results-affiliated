<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Letter extends Model
{
    public const TYPES = [
        'admission' => 'Admission letter',
        'twc' => 'To Whom It May Concern',
    ];

    /** The part of the reference number that names the letter type. */
    public const CODES = ['admission' => 'ADM', 'twc' => 'TWC'];

    protected $guarded = ['id'];

    protected $casts = ['snapshot' => 'array', 'revoked_at' => 'datetime', 'last_downloaded_at' => 'datetime'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function generator()
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
