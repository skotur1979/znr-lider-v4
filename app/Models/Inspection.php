<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use App\Models\Concerns\HasTransactionalWorkLocationActivityLink;
use App\Services\WorkLocationActivityLinkService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Inspection extends Model
{
    use SoftDeletes;
    use LogsActivity;
    use HasTransactionalWorkLocationActivityLink;

    protected static string $activityModule = 'Nadzori';

    protected $fillable = [
        'user_id',
        'work_location_id',
        'number',
        'inspection_type',
        'title',
        'location',
        'performed_at',
        'performed_by',
        'present_persons',
        'status',
        'overall_status',
        'five_s_score',
        'description',
        'conclusion',
        'attachments',
    ];

    protected $casts = [
        'work_location_id' => 'integer',
        'performed_at' => 'date',
        'attachments' => 'array',
        'five_s_score' => 'integer',
    ];

    protected static function booted(): void
    {
        /*
         * Validate optional work location ownership,
         * availability and user permissions.
         */

        static::saving(
            function (Inspection $inspection): void {

                app(
                    WorkLocationActivityLinkService::class
                )->validate($inspection);
            }
        );

        static::creating(function (Inspection $inspection) {
            if (blank($inspection->performed_by) && auth()->check()) {
                $inspection->performed_by = auth()->user()->name ?? null;
            }

            if (blank($inspection->inspection_type)) {
                $inspection->inspection_type = 'general';
            }
        });

        static::saved(function (Inspection $inspection) {
            $inspection->refreshFiveSScore();
        });
    }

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

    public function findings(): HasMany
    {
        return $this->hasMany(InspectionFinding::class)->latest();
    }

    public function zones(): HasMany
    {
        return $this->hasMany(InspectionZone::class)->orderBy('sort_order')->orderBy('id');
    }

    public function hasFiveSResults(): bool
    {
        return $this->zones()
            ->whereHas('answers')
            ->exists();
    }

    public function calculateFiveSScore(): ?int
    {
        $zonesWithAnswers = $this->zones()
            ->whereHas('answers')
            ->get();

        if ($zonesWithAnswers->isEmpty()) {
            return null;
        }

        $averagePercentage = $zonesWithAnswers->avg(function (InspectionZone $zone) {
            return (float) $zone->percentage;
        });

        if ($averagePercentage === null) {
            return null;
        }

        return (int) round($averagePercentage);
    }

    public function refreshFiveSScore(): void
    {
        $score = $this->calculateFiveSScore();

        if ($this->five_s_score !== $score) {
            $this->forceFill([
                'five_s_score' => $score,
            ])->saveQuietly();
        }
    }

    public function getFiveSScoreLabelAttribute(): string
    {
        $score = $this->calculateFiveSScore();

        return filled($score) ? $score . '%' : '-';
    }
}