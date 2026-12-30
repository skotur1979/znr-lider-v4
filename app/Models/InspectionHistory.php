<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class InspectionHistory extends Model
{
    protected $fillable = [
        'machine_id',
        'miscellaneous_id',
        'examination_valid_from',
        'examination_valid_until',
        'examiner',
        'report_number',
        'remark',
        'pdf',
        'archived_by',
    ];

    protected $casts = [
        'examination_valid_from' => 'date',
        'examination_valid_until' => 'date',
        'pdf' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(
            function (InspectionHistory $history): void {
                $hasMachine =
                    $history->machine_id !== null;

                $hasMiscellaneous =
                    $history->miscellaneous_id !== null;

                /*
                 * Povijesni zapis mora pripadati točno
                 * jednom matičnom zapisu.
                 */
                if ($hasMachine === $hasMiscellaneous) {
                    throw new InvalidArgumentException(
                        'Povijesno ispitivanje mora pripadati točno jednom matičnom zapisu.'
                    );
                }
            }
        );
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class)
            ->withTrashed();
    }

    public function miscellaneous(): BelongsTo
    {
        return $this->belongsTo(Miscellaneous::class)
            ->withTrashed();
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'archived_by'
        );
    }
}