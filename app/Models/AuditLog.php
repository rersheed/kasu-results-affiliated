<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['before' => 'array', 'after' => 'array'];

    /** The audit log is append-only: entries cannot be changed or deleted through the app. */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new \LogicException('Audit log entries cannot be changed.');
        });
        static::deleting(function () {
            throw new \LogicException('Audit log entries cannot be deleted.');
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function record(string $action, string $entity, $entityId = null, $before = null, $after = null, ?string $reason = null): self
    {
        return static::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
        ]);
    }
}
