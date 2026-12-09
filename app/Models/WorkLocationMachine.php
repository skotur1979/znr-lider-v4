<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkLocationMachine extends Model
{
    protected $table = 'work_location_machines';

    protected $fillable = [
        'work_location_id',
        'machine_id',
        'machine_id_snapshot',
        'machine_name',
        'assigned_at',
        'ended_at',
        'assigned_by_user_id',
        'ended_by_user_id',
        'notes',
        'end_reason',
    ];

    protected $casts = [
        'work_location_id' => 'integer',
        'machine_id' => 'integer',
        'machine_id_snapshot' => 'integer',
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

    public function machine(): BelongsTo
    {
        return $this->belongsTo(
            Machine::class,
            'machine_id'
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
