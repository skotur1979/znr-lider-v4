<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

abstract class BaseWorkLocationAssignment extends Model
{
    protected const SOURCE_MODEL = '';

    protected $fillable = [
        'work_location_id',
        'resource_id',
        'resource_id_snapshot',
        'resource_name',
        'assigned_at',
        'ended_at',
        'assigned_by_user_id',
        'ended_by_user_id',
        'notes',
        'end_reason',
    ];

    protected $casts = [
        'work_location_id' => 'integer',
        'resource_id' => 'integer',
        'resource_id_snapshot' => 'integer',
        'assigned_by_user_id' => 'integer',
        'ended_by_user_id' => 'integer',
        'assigned_at' => 'datetime',
        'ended_at' => 'datetime',
        'active_marker' => 'integer',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relacije
    |--------------------------------------------------------------------------
    */

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(
            WorkLocation::class,
            'work_location_id'
        );
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(
            static::SOURCE_MODEL,
            'resource_id'
        );
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'assigned_by_user_id'
        );
    }

    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'ended_by_user_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Status dodjele
    |--------------------------------------------------------------------------
    */

    public function scopeOpen(
        Builder $query
    ): Builder {
        return $query->whereNull(
            'ended_at'
        );
    }

    public function scopeEnded(
        Builder $query
    ): Builder {
        return $query->whereNotNull(
            'ended_at'
        );
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }
}
