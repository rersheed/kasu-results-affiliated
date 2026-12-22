<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScoreAmendment extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['old_values' => 'array', 'new_values' => 'array', 'decided_at' => 'datetime'];

    public function score()
    {
        return $this->belongsTo(Score::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
