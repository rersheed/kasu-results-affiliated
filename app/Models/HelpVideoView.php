<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HelpVideoView extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['first_opened_at' => 'datetime', 'last_opened_at' => 'datetime', 'completed_at' => 'datetime'];

    /** Watching 90% of a video counts as completed. */
    public const COMPLETE_AT = 0.9;

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function video()
    {
        return $this->belongsTo(HelpVideo::class, 'help_video_id');
    }
}
