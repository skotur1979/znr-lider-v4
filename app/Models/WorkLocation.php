<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class WorkLocation extends Model
{
    use SoftDeletes;
    use LogsActivity;

    protected static string $activityModule =
        'Lokacije i radilišta';

    /*
    |--------------------------------------------------------------------------
    | Vrste lokacija
    |--------------------------------------------------------------------------
    */

    public const TYPE_SITE = 'site';

    public const TYPE_WORKSITE = 'worksite';

    public const TYPE_CONSTRUCTION_SITE = 'construction_site';

    /*
    |--------------------------------------------------------------------------
    | Statusi lokacija
    |--------------------------------------------------------------------------
    */

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_COMPLETED = 'completed';

    /*
    |--------------------------------------------------------------------------
    | Zadane vrijednosti
    |--------------------------------------------------------------------------
    */

    protected $attributes = [
        'type' => self::TYPE_SITE,
        'status' => self::STATUS_ACTIVE,
        'country' => 'Hrvatska',
    ];

    /*
    |--------------------------------------------------------------------------
    | Polja modela
    |--------------------------------------------------------------------------
    */

    protected $fillable = [
        'user_id',
        'name',
        'code',
        'type',
        'status',
        'address',
        'postal_code',
        'city',
        'country',
        'responsible_employee_id',
        'responsible_name',
        'responsible_position',
        'responsible_phone',
        'responsible_email',
        'start_date',
        'planned_end_date',
        'actual_end_date',
        'client',
        'project_number',
        'description',
        'notes',
        'attachments',
        'archived_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'responsible_employee_id' => 'integer',
        'start_date' => 'date',
        'planned_end_date' => 'date',
        'actual_end_date' => 'date',
        'attachments' => 'array',
        'archived_at' => 'datetime',
    ];

    /*
    |--------------------------------------------------------------------------
    | Validacija i zaštita vlasništva
    |--------------------------------------------------------------------------
    */

    protected static function booted(): void
    {
        static::saving(function (WorkLocation $location): void {

            /*
             * Svaka lokacija mora pripadati organizaciji.
             */

            if ((int) $location->user_id <= 0) {
                throw ValidationException::withMessages([
                    'user_id' => 'Lokacija mora pripadati organizaciji.',
                ]);
            }

            /*
             * Vlasništvo postojeće lokacije ne smije
             * se naknadno mijenjati.
             */

            if (
                $location->exists
                && $location->isDirty('user_id')
            ) {
                throw ValidationException::withMessages([
                    'user_id' => 'Organizacija lokacije ne može se promijeniti.',
                ]);
            }

            /*
             * Naziv lokacije je obavezan.
             */

            if (blank($location->name)) {
                throw ValidationException::withMessages([
                    'name' => 'Naziv lokacije je obavezan.',
                ]);
            }

            /*
             * Provjera dozvoljenih vrsta lokacije.
             */

            if (
                ! array_key_exists(
                    $location->type,
                    static::typeOptions()
                )
            ) {
                throw ValidationException::withMessages([
                    'type' => 'Odabrana vrsta lokacije nije ispravna.',
                ]);
            }

            /*
             * Provjera dozvoljenih statusa.
             */

            if (
                ! array_key_exists(
                    $location->status,
                    static::statusOptions()
                )
            ) {
                throw ValidationException::withMessages([
                    'status' => 'Odabrani status lokacije nije ispravan.',
                ]);
            }

            /*
             * Lokacija s otvorenim dodjelama ne može
             * postati neaktivna, završena ili arhivirana
             * prije zaključivanja svih dodjela.
             */

            if (
                $location->exists
                && (
                    $location->isDirty('status')
                    || $location->isDirty('archived_at')
                )
                && ! $location->isAvailableForAssignments()
                && $location->hasOpenAssignments()
            ) {
                throw ValidationException::withMessages([
                    'status' =>
                        'Prije promjene statusa potrebno je zaključiti sve otvorene dodjele lokacije.',
                ]);
            }

            /*
             * Planirani završetak ne smije biti
             * prije početka radova.
             */

            if (
                $location->start_date
                && $location->planned_end_date
                && $location->planned_end_date->lt(
                    $location->start_date
                )
            ) {
                throw ValidationException::withMessages([
                    'planned_end_date' =>
                        'Planirani datum završetka ne može biti prije datuma početka.',
                ]);
            }

            /*
             * Stvarni završetak ne smije biti
             * prije početka radova.
             */

            if (
                $location->start_date
                && $location->actual_end_date
                && $location->actual_end_date->lt(
                    $location->start_date
                )
            ) {
                throw ValidationException::withMessages([
                    'actual_end_date' =>
                        'Stvarni datum završetka ne može biti prije datuma početka.',
                ]);
            }

            /*
             * Povezana odgovorna osoba mora pripadati
             * istoj organizaciji kao lokacija.
             */

            if ($location->responsible_employee_id !== null) {

                $employeeChanged =
                    ! $location->exists
                    || $location->isDirty(
                        'responsible_employee_id'
                    );

                $employeeQuery = Employee::query()
                    ->whereKey(
                        $location->responsible_employee_id
                    )
                    ->where(
                        'user_id',
                        $location->user_id
                    );

                /*
                 * Ranije povezana, soft-deleted osoba može
                 * ostati evidentirana zbog povijesti.
                 *
                 * Novo povezivanje obrisanog zaposlenika
                 * nije dozvoljeno.
                 */

                if (! $employeeChanged) {
                    $employeeQuery->withTrashed();
                }

                $employee = $employeeQuery->first();

                if (! $employee) {
                    throw ValidationException::withMessages([
                        'responsible_employee_id' =>
                            'Odgovorna osoba mora pripadati istoj organizaciji kao lokacija.',
                    ]);
                }

                /*
                 * Čuvamo ime odgovorne osobe i nakon
                 * eventualnog trajnog brisanja zaposlenika.
                 */

                if (
                    $employeeChanged
                    || blank($location->responsible_name)
                ) {
                    $location->responsible_name =
                        $employee->name;
                }
            }

        });

        /*
         * Lokacije s poviješću dodjela ne brišemo.
         * Njih arhiviramo uz očuvanje podataka.
         */

        static::deleting(function (WorkLocation $location): void {

            /*
             * Trajno fizicko brisanje nije dopusteno.
             * Lokacije koristimo iskljucivo uz SoftDeletes.
             */

            if ($location->isForceDeleting()) {

                throw ValidationException::withMessages([
                    'location' =>
                        'Trajno brisanje lokacija nije dopušteno.',
                ]);
            }

            /*
             * Prije brisanja sve aktivne dodjele
             * moraju biti zakljucene kroz lifecycle servis.
             *
             * Povijest dodjela i prilozi ostaju sacuvani.
             */

            if ($location->hasOpenAssignments()) {

                throw ValidationException::withMessages([
                    'location' =>
                        'Prije brisanja lokacije potrebno je zaključiti sve aktivne dodjele.',
                ]);
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Relacije
    |--------------------------------------------------------------------------
    */

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function responsibleEmployee(): BelongsTo
    {
        return $this->belongsTo(
            Employee::class,
            'responsible_employee_id'
        );
    }
    /*
    |--------------------------------------------------------------------------
    | Dodjele zaposlenika i radne opreme
    |--------------------------------------------------------------------------
    */

    public function employeeAssignments(): HasMany
    {
        return $this->hasMany(
            WorkLocationEmployee::class,
            'work_location_id'
        );
    }

    public function machineAssignments(): HasMany
    {
        return $this->hasMany(
            WorkLocationMachine::class,
            'work_location_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Otvorene dodjele
    |--------------------------------------------------------------------------
    */

    public function openEmployeeAssignments(): HasMany
    {
        return $this->employeeAssignments()
            ->whereNull('ended_at');
    }

    public function openMachineAssignments(): HasMany
    {
        return $this->machineAssignments()
            ->whereNull('ended_at');
    }


    /*
    |--------------------------------------------------------------------------
    | Ostale povezane evidencije lokacije
    |--------------------------------------------------------------------------
    */

    public function fireAssignments(): HasMany
    {
        return $this->hasMany(
            WorkLocationFire::class,
            'work_location_id'
        );
    }

    public function chemicalAssignments(): HasMany
    {
        return $this->hasMany(
            WorkLocationChemical::class,
            'work_location_id'
        );
    }

    public function firstAidKitAssignments(): HasMany
    {
        return $this->hasMany(
            WorkLocationFirstAidKit::class,
            'work_location_id'
        );
    }

    public function miscellaneousAssignments(): HasMany
    {
        return $this->hasMany(
            WorkLocationMiscellaneous::class,
            'work_location_id'
        );
    }

    public function documentationAssignments(): HasMany
    {
        return $this->hasMany(
            WorkLocationDocumentationItem::class,
            'work_location_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Otvorene dodjele ostalih evidencija
    |--------------------------------------------------------------------------
    */

    public function openFireAssignments(): HasMany
    {
        return $this->fireAssignments()
            ->whereNull('ended_at');
    }

    public function openChemicalAssignments(): HasMany
    {
        return $this->chemicalAssignments()
            ->whereNull('ended_at');
    }

    public function openFirstAidKitAssignments(): HasMany
    {
        return $this->firstAidKitAssignments()
            ->whereNull('ended_at');
    }

    public function openMiscellaneousAssignments(): HasMany
    {
        return $this->miscellaneousAssignments()
            ->whereNull('ended_at');
    }

    public function openDocumentationAssignments(): HasMany
    {
        return $this->documentationAssignments()
            ->whereNull('ended_at');
    }

    /*
    |--------------------------------------------------------------------------
    | Provjera povijesti i otvorenih dodjela
    |--------------------------------------------------------------------------
    */

    public function assignmentRelationNames(): array
    {
        return [
            'employeeAssignments',
            'machineAssignments',
            'fireAssignments',
            'chemicalAssignments',
            'firstAidKitAssignments',
            'miscellaneousAssignments',
            'documentationAssignments',
        ];
    }

    public function hasAssignmentHistory(): bool
    {
        foreach ($this->assignmentRelationNames() as $relation) {

            if ($this->{$relation}()->exists()) {
                return true;
            }
        }

        return false;
    }

        /*
    |--------------------------------------------------------------------------
    | Provjera dopuštenosti brisanja lokacije
    |--------------------------------------------------------------------------
    */

    public function canBeDeletedSafely(): bool
    {
        return ! $this->trashed()
            && ! $this->hasOpenAssignments();
    }

    public function hasOpenAssignments(): bool
    {
        foreach ($this->assignmentRelationNames() as $relation) {

            if (
                $this->{$relation}()
                    ->whereNull('ended_at')
                    ->exists()
            ) {
                return true;
            }
        }

        return false;
    }

    /*
    |--------------------------------------------------------------------------
    | Opcije za obrasce i filtre
    |--------------------------------------------------------------------------
    */

    public static function typeOptions(): array
    {
        return [
            self::TYPE_SITE => 'Stalna lokacija',
            self::TYPE_WORKSITE => 'Radilište',
            self::TYPE_CONSTRUCTION_SITE => 'Gradilište',
        ];
    }

    public static function statusOptions(): array
    {
        return [
            self::STATUS_ACTIVE => 'Aktivna',
            self::STATUS_INACTIVE => 'Neaktivna',
            self::STATUS_COMPLETED => 'Završena',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Pomoćne funkcije
    |--------------------------------------------------------------------------
    */

        /*
    |--------------------------------------------------------------------------
    | Privatni prilozi lokacije
    |--------------------------------------------------------------------------
    */

    public function attachmentDirectory(): string
    {
        if (
            ! $this->exists
            || (int) $this->getKey() <= 0
            || (int) $this->user_id <= 0
        ) {
            throw new \LogicException(
                'Lokacija mora biti spremljena prije dodavanja priloga.'
            );
        }

        return 'work-locations/'
            . $this->user_id
            . '/'
            . $this->getKey()
            . '/attachments';
    }

    public function isSafeAttachmentPath(
        string $path
    ): bool {
        if (
            ! $this->exists
            || (int) $this->getKey() <= 0
            || (int) $this->user_id <= 0
        ) {
            return false;
        }

        $prefix =
            $this->attachmentDirectory() . '/';

        if (! str_starts_with($path, $prefix)) {
            return false;
        }

        $fileName = substr(
            $path,
            strlen($prefix)
        );

        return preg_match(
            '/\A[A-Za-z0-9][A-Za-z0-9._-]*\.(?:pdf|doc|docx|xls|xlsx|jpg|jpeg|png|gif|webp)\z/i',
            $fileName
        ) === 1;
    }

    public function hasAttachment(
        string $path
    ): bool {
        return $this->isSafeAttachmentPath($path)
            && in_array(
                $path,
                $this->attachments ?? [],
                true
            );
    }

    public function isTemporary(): bool
    {
        return in_array(
            $this->type,
            [
                self::TYPE_WORKSITE,
                self::TYPE_CONSTRUCTION_SITE,
            ],
            true
        );
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function isAvailableForAssignments(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ! $this->isArchived()
            && ! $this->trashed();
    }

    public function isPlannedEndOverdue(): bool
    {
        return $this->isTemporary()
            && $this->isAvailableForAssignments()
            && $this->planned_end_date !== null
            && $this->planned_end_date->lt(today());
    }
}
