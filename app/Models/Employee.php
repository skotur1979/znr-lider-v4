<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class Employee extends Model
{
    use SoftDeletes;
    use LogsActivity;
    use \App\Models\Concerns\HasTransactionalWorkLocationDeletion;

    protected static string $activityModule = 'Zaposlenici';

    /*
     * Edukacije zaposlenika koje imaju
     * izričito evidentiran datum isteka.
     *
     * Prva pomoć namjerno nije uključena.
     */
    public const DATED_EDUCATION_DEADLINE_COLUMNS = [
        'toxicology_valid_until',
        'handling_flammable_materials_valid_until',
        'employers_authorization_valid_until',
    ];

    public const FIRE_PROTECTION_TRAINING_DAYS = 30;

    protected $fillable = [
        'user_id',
        'name',
        'job_title',
        'education',
        'place_of_birth',
        'name_of_parents',
        'address',
        'gender',
        'OIB',
        'phone',
        'email',
        'workplace',
        'organization_unit',
        'contract_type',
        'employeed_at',
        'contract_ended_at',
        'medical_examination_valid_from',
        'medical_examination_valid_until',
        'article',
        'remark',
        'occupational_safety_valid_from',
        'fire_protection_valid_from',
        'fire_protection_statement_at',
        'evacuation_valid_from',
        'first_aid_valid_from',
        'first_aid_valid_until',
        'toxicology_valid_from',
        'toxicology_valid_until',
        'handling_flammable_materials_valid_from',
        'handling_flammable_materials_valid_until',
        'employers_authorization_valid_from',
        'employers_authorization_valid_until',
        'pdf',
    ];

    protected $casts = [
        'employeed_at' => 'date',
        'contract_ended_at' => 'date',
        'medical_examination_valid_from' => 'date',
        'medical_examination_valid_until' => 'date',
        'occupational_safety_valid_from' => 'date',
        'fire_protection_valid_from' => 'date',
        'fire_protection_statement_at' => 'date',
        'evacuation_valid_from' => 'date',
        'first_aid_valid_from' => 'date',
        'first_aid_valid_until' => 'date',
        'toxicology_valid_from' => 'date',
        'toxicology_valid_until' => 'date',
        'handling_flammable_materials_valid_from' => 'date',
        'handling_flammable_materials_valid_until' => 'date',
        'employers_authorization_valid_from' => 'date',
        'employers_authorization_valid_until' => 'date',
        'pdf' => 'array',
    ];


    /**
     * Provjera kronološkog redoslijeda datuma
     * prije spremanja zaposlenika.
     *
     * Vrijedi za stvaranje i uređivanje zapisa.
     * Postojeći podaci ne mijenjaju se automatski.
     */
    protected static function booted(): void
    {
        parent::booted();

        static::saving(function (Employee $employee): void {
            $datePairs = [
                [
                    'employeed_at',
                    'contract_ended_at',
                    'Datum prekida ugovora ne može biti prije datuma zaposlenja.',
                ],
                [
                    'medical_examination_valid_from',
                    'medical_examination_valid_until',
                    'Liječnički pregled: Vrijedi do ne može biti prije Vrijedi od.',
                ],
                [
                    'toxicology_valid_from',
                    'toxicology_valid_until',
                    'Toksikologija: Vrijedi do ne može biti prije Vrijedi od.',
                ],
                [
                    'handling_flammable_materials_valid_from',
                    'handling_flammable_materials_valid_until',
                    'Rukovanje zapaljivim tekućinama i plinovima: Vrijedi do ne može biti prije Vrijedi od.',
                ],
                [
                    'employers_authorization_valid_from',
                    'employers_authorization_valid_until',
                    'Ovlaštenik poslodavca: Vrijedi do ne može biti prije Vrijedi od.',
                ],
            ];

            foreach ($datePairs as [$startField, $endField, $message]) {
                $start = $employee->getAttribute($startField);
                $end = $employee->getAttribute($endField);

                if ($start === null || $end === null) {
                    continue;
                }

                if ($end->lt($start)) {
                    throw ValidationException::withMessages([
                        $endField => $message,
                    ]);
                }
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(EmployeeCertificate::class, 'employee_id');
    }

    public function alcoholTests(): HasMany
    {
        return $this->hasMany(EmployeeAlcoholTest::class, 'employee_id');
    }

    public function latestAlcoholTest(): HasOne
    {
        return $this->hasOne(EmployeeAlcoholTest::class, 'employee_id')->latestOfMany('test_date');
    }

    public function nightWorkReferrals(): HasMany
    {
        return $this->hasMany(NightWorkReferral::class);
    }

    public function getOibAttribute(): ?string
    {
        return $this->attributes['OIB'] ?? null;
    }

    public function znrTrainingDueDate(): ?Carbon
    {
        if ($this->occupational_safety_valid_from) {
            return null;
        }

        if (! $this->employeed_at) {
            return null;
        }

        return Carbon::parse($this->employeed_at)->addDays(60)->startOfDay();
    }

    public function znrTrainingStatus(): string
    {
        $dueDate = $this->znrTrainingDueDate();

        if (! $dueDate) {
            return 'completed';
        }

        $today = Carbon::today();
        $soon = $today->copy()->addDays(30);

        if ($dueDate->lt($today)) {
            return 'expired';
        }

        if ($dueDate->lte($soon)) {
            return 'expiring';
        }

        return 'ok';
    }

    public function isZnrTrainingExpired(): bool
    {
        return $this->znrTrainingStatus() === 'expired';
    }

    public function isZnrTrainingExpiring(): bool
    {
        return $this->znrTrainingStatus() === 'expiring';
    }

    public function znrTrainingDueLabel(): ?string
    {
        return $this->znrTrainingDueDate()?->format('d.m.Y.');
    }

    public function znrTrainingTooltip(): string
    {
        if ($this->occupational_safety_valid_from) {
            return 'ZNR osposobljavanje je upisano.';
        }

        if (! $this->employeed_at) {
            return 'Nije upisan datum zaposlenja.';
        }

        return 'ZNR treba položiti najkasnije do ' . $this->znrTrainingDueDate()?->format('d.m.Y.') . ' (60 dana od zaposlenja).';
    }

    public function znrTrainingBadgeColor(): string
    {
        return match ($this->znrTrainingStatus()) {
            'expired' => 'danger',
            'expiring' => 'warning',
            'ok' => 'gray',
            default => 'success',
        };
    }

    public function znrTrainingBadgeIcon(): string
    {
        return match ($this->znrTrainingStatus()) {
            'expired' => 'heroicon-m-exclamation-triangle',
            'expiring' => 'heroicon-m-clock',
            'ok' => 'heroicon-m-information-circle',
            default => 'heroicon-m-check-circle',
        };
    }

    /*
    |--------------------------------------------------------------------------
    | ZAŠTITA OD POŽARA – ROK OD 30 DANA
    |--------------------------------------------------------------------------
    */

    public function fireProtectionTrainingDueDate(): ?Carbon
    {
        if ($this->fire_protection_valid_from) {
            return null;
        }

        if (! $this->employeed_at) {
            return null;
        }

        return Carbon::parse($this->employeed_at)
            ->addDays(self::FIRE_PROTECTION_TRAINING_DAYS)
            ->startOfDay();
    }

    public function fireProtectionTrainingStatus(): string
    {
        if ($this->fire_protection_valid_from) {
            return 'completed';
        }

        $dueDate = $this->fireProtectionTrainingDueDate();

        if (! $dueDate) {
            return 'missing';
        }

        $today = Carbon::today();
        $soon = $today->copy()->addDays(30);

        if ($dueDate->lt($today)) {
            return 'expired';
        }

        if ($dueDate->lte($soon)) {
            return 'expiring';
        }

        return 'ok';
    }

    public function isFireProtectionTrainingExpired(): bool
    {
        return $this->fireProtectionTrainingStatus() === 'expired';
    }

    public function isFireProtectionTrainingExpiring(): bool
    {
        return $this->fireProtectionTrainingStatus() === 'expiring';
    }

    public function fireProtectionTrainingDueLabel(): ?string
    {
        return $this->fireProtectionTrainingDueDate()
            ?->format('d.m.Y.');
    }

    public function fireProtectionTrainingDisplayLabel(): string
    {
        if ($this->fire_protection_valid_from) {
            return $this->fire_protection_valid_from
                ->format('d.m.Y.');
        }

        if ($this->fireProtectionTrainingDueDate()) {
            return 'Rok: '
                . $this->fireProtectionTrainingDueLabel();
        }

        return '—';
    }

    public function fireProtectionTrainingTooltip(): string
    {
        if ($this->fire_protection_valid_from) {
            return 'Osposobljavanje iz zaštite od požara je evidentirano.';
        }

        if (! $this->employeed_at) {
            return 'Nije upisan datum zaposlenja.';
        }

        return 'Osposobljavanje iz zaštite od požara potrebno je evidentirati najkasnije do '
            . $this->fireProtectionTrainingDueLabel()
            . ' (30 dana od zaposlenja).';
    }

    public function fireProtectionTrainingBadgeColor(): string
    {
        return match ($this->fireProtectionTrainingStatus()) {
            'expired' => 'danger',
            'expiring' => 'warning',
            'completed' => 'success',
            default => 'gray',
        };
    }

    public function fireProtectionTrainingBadgeIcon(): string
    {
        return match ($this->fireProtectionTrainingStatus()) {
            'expired' => 'heroicon-m-exclamation-triangle',
            'expiring' => 'heroicon-m-clock',
            'completed' => 'heroicon-m-check-circle',
            'ok' => 'heroicon-m-information-circle',
            default => 'heroicon-m-minus-circle',
        };
    }

    public function scopeFireProtectionTrainingExpired(
        Builder $query
    ): Builder {
        $today = Carbon::today();

        return $query
            ->whereNull('employees.fire_protection_valid_from')
            ->whereNotNull('employees.employeed_at')
            ->whereDate(
                'employees.employeed_at',
                '<',
                $today->copy()->subDays(
                    self::FIRE_PROTECTION_TRAINING_DAYS
                )
            );
    }

    public function scopeFireProtectionTrainingExpiring(
        Builder $query
    ): Builder {
        $today = Carbon::today();

        return $query
            ->whereNull('employees.fire_protection_valid_from')
            ->whereNotNull('employees.employeed_at')
            ->whereDate(
                'employees.employeed_at',
                '>=',
                $today->copy()->subDays(
                    self::FIRE_PROTECTION_TRAINING_DAYS
                )
            )
            ->whereDate(
                'employees.employeed_at',
                '<=',
                $today->copy()
                    ->addDays(30)
                    ->subDays(self::FIRE_PROTECTION_TRAINING_DAYS)
            );
    }

    public static function countDatedEducationDeadlines(
        Builder $query,
        \Carbon\CarbonInterface $today,
        ?\Carbon\CarbonInterface $soonDate = null
    ): int {
        $count = 0;

        $model = $query->getModel();

        $availableColumns = $model
            ->getConnection()
            ->getSchemaBuilder()
            ->getColumnListing(
                $model->getTable()
            );

        foreach (
            self::DATED_EDUCATION_DEADLINE_COLUMNS
            as $column
        ) {
            if (
                ! in_array(
                    $column,
                    $availableColumns,
                    true
                )
            ) {
                continue;
            }

            $qualifiedColumn = $model
                ->qualifyColumn($column);

            $deadlineQuery = (clone $query)
                ->whereNotNull($qualifiedColumn);

            if ($soonDate === null) {
                $deadlineQuery->whereDate(
                    $qualifiedColumn,
                    '<',
                    $today
                );
            } else {
                $deadlineQuery
                    ->whereDate(
                        $qualifiedColumn,
                        '>=',
                        $today
                    )
                    ->whereDate(
                        $qualifiedColumn,
                        '<=',
                        $soonDate
                    );
            }

            $count += $deadlineQuery->count();
        }

        return $count;
    }
}