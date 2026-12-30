<?php

namespace App\Models;

use App\Models\Category;
use App\Models\Concerns\LogsActivity;
use App\Models\QrCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Miscellaneous extends Model
{
    use SoftDeletes;
    use LogsActivity;
    use \App\Models\Concerns\HasTransactionalWorkLocationDeletion;

    protected static string $activityModule = 'Ostala ispitivanja';

    protected $table = 'miscellaneouses';

    protected $fillable = [
        'user_id',
        'category_id',
        'name',
        'examiner',
        'report_number',
        'examination_valid_from',
        'examination_valid_until',
        'remark',
        'pdf',
    ];

    protected $casts = [
        'examination_valid_from' => 'date',
        'examination_valid_until' => 'date',
        'pdf' => 'array',
    ];

    protected static function booted(): void
    {
        /*
        * Priprema sigurnog čišćenja povijesnih priloga
        * isključivo kod trajnog brisanja ispitivanja.
        */
        static::deleting(
            function (Miscellaneous $miscellaneous): void {
                if (! $miscellaneous->isForceDeleting()) {
                    return;
                }

                app(
                    \App\Services\InspectionHistoryCleanupService::class
                )->scheduleForForceDeletion(
                    $miscellaneous
                );
            }
        );

        static::forceDeleted(
            function (
                Miscellaneous $miscellaneous
            ): void {
                QrCode::query()
                    ->where(
                        'type',
                        'miscellaneous'
                    )
                    ->where(
                        'qrable_type',
                        Miscellaneous::class
                    )
                    ->where(
                        'qrable_id',
                        $miscellaneous->getKey()
                    )
                    ->delete();
            }
        );
    }
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
    public function inspectionHistories(): HasMany
    {
        return $this->hasMany(
            InspectionHistory::class,
            'miscellaneous_id'
        )
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}