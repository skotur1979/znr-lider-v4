<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use App\Models\Concerns\HasTransactionalWorkLocationActivityLink;
use App\Models\User;
use App\Services\WorkLocationActivityLinkService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Incident extends Model
{
    use SoftDeletes;
    use LogsActivity;
    use HasTransactionalWorkLocationActivityLink;

    protected static string $activityModule = 'Incidenti';

    protected $fillable = [
        'user_id',
        'work_location_id',
        'location',
        'type_of_incident',
        'permanent_or_temporary',
        'date_occurred',
        'date_of_return',
        'working_days_lost',
        'causes_of_injury',
        'accident_injury_type',
        'injured_body_part',
        'image_path',
        'other',
        'investigation_report',
    ];

    protected $casts = [
        'work_location_id' => 'integer',
        'date_occurred' => 'date',
        'date_of_return' => 'date',
        'investigation_report' => 'array',
        'active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(
            WorkLocation::class,
            'work_location_id'
        )->withTrashed();
    }

    protected static function booted(): void
    {
        static::saving(
            function (Incident $incident): void {

                /*
                 * Sigurna i neobavezna poveznica
                 * s lokacijom ili radilištem.
                 */

                app(
                    WorkLocationActivityLinkService::class
                )->validate($incident);

                if (
                    strtoupper(
                        trim(
                            (string) $incident->type_of_incident
                        )
                    ) !== 'LTA'
                ) {
                    $incident->date_of_return = null;
                    $incident->working_days_lost = null;
                }
            }
        );
    }
}