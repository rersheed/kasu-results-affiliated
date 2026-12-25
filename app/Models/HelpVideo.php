<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class HelpVideo extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];

    public const AUDIENCES = ['kasu' => 'KASU staff', 'school' => 'College admins', 'all' => 'Everyone'];

    public function views()
    {
        return $this->hasMany(HelpVideoView::class);
    }

    /** Audiences a user sees: KASU staff see kasu + all, school admins school + all, the super admin everything. */
    public static function audiencesFor(User $user): array
    {
        if ($user->isSuperAdmin()) {
            return array_keys(self::AUDIENCES);
        }

        return $user->isKasu() ? ['kasu', 'all'] : ['school', 'all'];
    }

    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        return $q->whereIn('audience', static::audiencesFor($user));
    }

    public function isVisibleTo(User $user): bool
    {
        return in_array($this->audience, static::audiencesFor($user), true);
    }

    /** Users this video is meant for (used for "who has not watched yet"); the super admin is not counted. */
    public function audienceUsers()
    {
        $roles = match ($this->audience) {
            'kasu' => ['kasu_admin', 'kasu_officer'],
            'school' => ['school_admin', 'school_officer'],
            default => ['kasu_admin', 'kasu_officer', 'school_admin', 'school_officer'],
        };

        return User::whereIn('role', $roles)->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true));
    }

    /**
     * The video id from a YouTube link: youtu.be/ID, youtube.com/watch?v=ID, /shorts/ID, /embed/ID, /live/ID,
     * on www., m. or music. hosts and youtube-nocookie.com. Returns null for anything else.
     */
    public static function youtubeId(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        $id = null;
        if ($host === 'youtu.be') {
            $id = explode('/', trim($path, '/'))[0] ?? null;
        } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
            if ($path === '/watch') {
                parse_str($parts['query'] ?? '', $q);
                $id = $q['v'] ?? null;
            } elseif (preg_match('#^/(shorts|embed|live|v)/([^/?]+)#', $path, $m)) {
                $id = $m[2];
            }
        }

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
    }
}
