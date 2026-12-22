<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class HelpFaq extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];

    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        return $q->whereIn('audience', HelpVideo::audiencesFor($user));
    }
}
