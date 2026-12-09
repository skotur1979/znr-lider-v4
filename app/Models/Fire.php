<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Fire extends Model
{
    use SoftDeletes;
    use LogsActivity;
    use \App\Models\Concerns\HasTransactionalWorkLocationDeletion;

    protected static string $activityModule =
        'Vatrogasni aparati';

    protected $fillable = [
        'user_id',
        'place',
        'type',
        'factory_number_year_of_production',
        'serial_label_number',
        'examination_valid_from',
        'examination_valid_until',
        'regular_examination_valid_from',
        'service',
        'visible',
        'remark',
        'action',
        'pdf',
    ];

    protected $casts = [
        'examination_valid_from' =>
            'date',

        'examination_valid_until' =>
            'date',

        'regular_examination_valid_from' =>
            'date',

        'pdf' =>
            'array',
    ];

    protected function regularExaminationValidUntil(): Attribute
    {
        return Attribute::make(
            get: function () {
                if (
                    ! $this
                        ->regular_examination_valid_from
                ) {
                    return null;
                }

                return $this
                    ->regular_examination_valid_from
                    ->copy()
                    ->addMonthsNoOverflow(3);
            },
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class
        );
    }

    public function qrCode(): MorphOne
    {
        return $this
            ->morphOne(
                QrCode::class,
                'qrable'
            )
            ->where(
                'type',
                'fire'
            );
    }

    protected static function booted(): void
    {
        static::forceDeleted(
            function (Fire $fire): void {
                QrCode::query()
                    ->where(
                        'type',
                        'fire'
                    )
                    ->where(
                        'qrable_type',
                        static::class
                    )
                    ->where(
                        'qrable_id',
                        $fire->getKey()
                    )
                    ->delete();
            }
        );
    }
}
