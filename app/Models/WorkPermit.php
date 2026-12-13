<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use App\Models\Concerns\HasTransactionalWorkLocationActivityLink;
use App\Services\FormVersionService;
use App\Services\WorkLocationActivityLinkService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class WorkPermit extends Model
{
    use SoftDeletes;
    use LogsActivity;
    use HasTransactionalWorkLocationActivityLink;

    protected static string $activityModule = 'Dozvole za rad';

    protected $fillable = [
        'user_id',
        'work_location_id',
        'form_version',
        'permit_number',
        'issue_date',
        'valid_from',
        'valid_until',
        'work_types',
        'other_work_type',
        'request_or_regulation',
        'executor_types',
        'worker_1',
        'worker_2',
        'worker_3',
        'worker_4',
        'worker_5',
        'worker_6',
        'worker_7',
        'worker_8',
        'worker_9',
        'work_description',
        'contact_person',
        'phone',
        'required_measures',
        'additional_measures',
        'required_equipment',
        'work_hazards',
        'other_hazard',
        'required_ppe',
        'requester_name',
        'requester_signature',
        'approver_name',
        'approver_signature',
        'extension_valid_from',
        'extension_valid_until',
        'extension_approver_name',
        'extension_approver_signature',
        'works_finished',
        'unfinished_reason',
        'checked_after',
        'verification_name',
        'verification_signature',
        'verification_date',
        'verification_time',
    ];

    protected $casts = [
        'work_location_id' => 'integer',
        'issue_date' => 'date',
        'valid_from' => 'datetime',
        'valid_until' => 'datetime',
        'work_types' => 'array',
        'executor_types' => 'array',
        'required_measures' => 'array',
        'work_hazards' => 'array',
        'required_ppe' => 'array',
        'extension_valid_from' => 'datetime',
        'extension_valid_until' => 'datetime',
        'works_finished' => 'boolean',
        'verification_date' => 'date',
    ];

    protected static function booted(): void
    {
        /*
         * Ownership i verzija obrasca.
         */
        static::creating(function (self $record): void {
            if (
                blank($record->user_id)
                && auth()->check()
            ) {
                $record->user_id =
                    auth()->user()?->ownerId()
                    ?? auth()->id();
            }

            if (blank($record->form_version)) {
                $record->form_version =
                    FormVersionService::currentWorkPermit();
            }
        });

        /*
         * Integritet datuma.
         *
         * Ova provjera radi neovisno o Filament formi,
         * odnosno vrijedi i za API, import, Tinker
         * i ostale načine spremanja modela.
         */
        static::saving(function (self $record): void {

            /*
             * Provjera neobaveznog povezivanja
             * dozvole s lokacijom ili radilištem.
             */

            app(
                WorkLocationActivityLinkService::class
            )->validate($record);

            if (
                $record->valid_from
                && $record->valid_until
                && $record->valid_until->lt(
                    $record->valid_from
                )
            ) {
                throw ValidationException::withMessages([
                    'valid_until' =>
                        'Datum i vrijeme "Vrijedi do" ne mogu biti prije "Vrijedi od".',
                ]);
            }

            if (
                $record->extension_valid_from
                && $record->extension_valid_until
                && $record->extension_valid_until->lt(
                    $record->extension_valid_from
                )
            ) {
                throw ValidationException::withMessages([
                    'extension_valid_until' =>
                        'Datum i vrijeme završetka produženja ne mogu biti prije početka produženja.',
                ]);
            }

            // Datum izdavanja ne smije biti nakon početka valjanosti.
            if (
                $record->issue_date
                && $record->valid_from
                && $record->issue_date->toDateString()
                    > $record->valid_from->toDateString()
            ) {
                throw ValidationException::withMessages([
                    'issue_date' =>
                        'Datum izdavanja ne može biti nakon početka valjanosti dozvole.',
                ]);
            }

            // Produženje ne smije započeti prije izvorne valjanosti.
            if (
                $record->extension_valid_from
                && $record->valid_from
                && $record->extension_valid_from->lt($record->valid_from)
            ) {
                throw ValidationException::withMessages([
                    'extension_valid_from' =>
                        'Produženje ne može započeti prije početka izvorne dozvole.',
                ]);
            }

            // Završetak produženja ne smije prethoditi izvornom isteku.
            if (
                $record->extension_valid_until
                && $record->valid_until
                && $record->extension_valid_until->lt($record->valid_until)
            ) {
                throw ValidationException::withMessages([
                    'extension_valid_until' =>
                        'Produženje ne može završiti prije izvornog isteka dozvole.',
                ]);
            }

            // Vrijeme provjere: 24-satni zapis HH:mm.
            if (
                filled($record->verification_time)
                && preg_match(
                    '/^(?:[01]\d|2[0-3]):[0-5]\d$/',
                    (string) $record->verification_time
                ) !== 1
            ) {
                throw ValidationException::withMessages([
                    'verification_time' =>
                        'Vrijeme provjere mora biti u formatu HH:mm (npr. 14:30).',
                ]);
            }

            if (
                filled($record->verification_time)
                && ! $record->verification_date
            ) {
                throw ValidationException::withMessages([
                    'verification_date' =>
                        'Unesite datum provjere kada unosite vrijeme.',
                ]);
            }

            if ($record->verification_date) {
                $checkDate = $record->verification_date->toDateString();

                if (
                    $record->issue_date
                    && $checkDate < $record->issue_date->toDateString()
                ) {
                    throw ValidationException::withMessages([
                        'verification_date' =>
                            'Datum provjere ne može biti prije datuma izdavanja.',
                    ]);
                }

                if (
                    $record->valid_from
                    && $checkDate < $record->valid_from->toDateString()
                ) {
                    throw ValidationException::withMessages([
                        'verification_date' =>
                            'Datum provjere ne može biti prije početka radova.',
                    ]);
                }

                if (
                    $record->valid_from
                    && filled($record->verification_time)
                    && $checkDate === $record->valid_from->toDateString()
                    && $record->valid_from->format('H:i')
                        > $record->verification_time
                ) {
                    throw ValidationException::withMessages([
                        'verification_time' =>
                            'Vrijeme provjere ne može biti prije početka valjanosti dozvole.',
                    ]);
                }
            }

        });
    }

    public static function workTypeOptions(): array
    {
        return [
            'hot_work' =>
                'Vrući radovi',

            'work_at_height' =>
                'Radovi na visini',

            'electrical_work' =>
                'Električarski radovi',

            'hazardous_chemicals' =>
                'Rad s opasnim kemikalijama',

            'other' =>
                'Ostalo',
        ];
    }

    public static function executorTypeOptions(): array
    {
        return [
            'company_employees' =>
                'Zaposlenici tvrtke',

            'external_contractors' =>
                'Vanjski izvođači',
        ];
    }

    public static function requiredMeasuresOptions(): array
    {
        return [
            'remove_flammable_material' =>
                'Ukloniti zapaljivi materijal u zoni rada od 10 m',

            'place_fire_extinguishers' =>
                'U zoni rada postaviti aparate za gašenje požara',

            'check_welding_bottles' =>
                'Provjeriti ispravnost boca za zavarivanje',

            'check_welding_hoses' =>
                'Provjeriti ispravnost crijeva opreme za zavarivanje',

            'cover_openings' =>
                'Pokriti sve otvore u krugu 10 m',

            'check_grounding_cable' =>
                'Provjeriti stanje napojnog kabela za uzemljenje',

            'fire_blankets' =>
                'Postaviti požarne pokrivače za zadržavanje iskri',

            'additional_lighting' =>
                'Osigurati dodatnu rasvjetu',

            'check_dangerous_gases' =>
                'Provjeriti prisutnost opasnih plinova',

            'mark_work_area' =>
                'Ograditi i označiti mjesto rada',

            'lototo' =>
                'Upotreba LOTOTO sustava rada',

            'additional_risk_assessment' =>
                'Dodatna procjena rizika',

            'mandatory_scaffold' =>
                'Obavezno korištenje radne skele',

            'safety_rope' =>
                'Sigurnosno uže',

            'additional_access_exit' =>
                'Dodatni pristup / izlaz',

            'five_rules_electrical' =>
                '5 pravila za rad na el. postrojenjima i instalacijama',
        ];
    }

    public static function hazardOptions(): array
    {
        return [
            'fall_from_height' =>
                'Pad s visine',

            'sharp_objects' =>
                'Oštri predmeti',

            'mechanical_lifting' =>
                'Mehaničko podizanje',

            'stored_energy' =>
                'Pohranjena energija',

            'hot_cold_surfaces' =>
                'Vruće / hladne površine',

            'acids_alkalis' =>
                'Kiseline / lužine',

            'heavy_loads' =>
                'Teški tereti',

            'electrical_hazard' =>
                'Električna opasnost',

            'lack_of_oxygen' =>
                'Nedostatak kisika',

            'crushing' =>
                'Zgnječenja / prignječenja',

            'vehicle_impact' =>
                'Udar / nalet vozila',

            'bad_weather' =>
                'Loši vremenski uvjeti',

            'noise' =>
                'Buka',

            'explosive_flammable' =>
                'Eksplozivne / zapaljive tvari',

            'outdoor_work' =>
                'Rad na otvorenom',

            'poor_lighting' =>
                'Nedovoljna osvijetljenost',

            'confined_space' =>
                'Rad u skučenom prostoru',

            'repetitive_movements' =>
                'Ponavljajući pokreti',

            'walking_surfaces' =>
                'Površine za kretanje',

            'high_pressure' =>
                'Visoki tlak',

            'prolonged_work' =>
                'Produljeni rad',

            'eye_strain' =>
                'Napor vida',

            'dangerous_vapors_gases' =>
                'Opasne pare / plinovi',

            'other' =>
                'Ostalo',
        ];
    }

    public static function ppeOptions(): array
    {
        return [
            'safety_shoes' =>
                'Zaštitne cipele s kapicom',

            'safety_glasses' =>
                'Zaštitne naočale',

            'hearing_protection' =>
                'Antifoni ili čepići',

            'helmet' =>
                'Zaštitna kaciga',

            'work_clothes' =>
                'Radno odijelo',

            'protective_mask' =>
                'Zaštitna maska',

            'respirator' =>
                'Respirator',

            'welding_mask' =>
                'Maska za zavarivanje',

            'rubber_boots' =>
                'Gumene čizme',

            'half_mask' =>
                'Zaštitna polumaska',

            'reflective_vest' =>
                'Reflektirajući prsluk',

            'cap_with_protection' =>
                'Šilt kapa s zaštitom',

            'protective_gloves' =>
                'Zaštitne rukavice',

            'face_shield' =>
                'Zaštitni vizir',

            'fall_protection_belt' =>
                'Pojas za rad na visini',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class
        );
    }

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(
            WorkLocation::class,
            'work_location_id'
        )->withTrashed();
    }

    public static function formVersions(): array
    {
        return FormVersionService::workPermitVersions();
    }

    public function getFormVersionLabelAttribute(): string
    {
        return FormVersionService::workPermitVersions()[
            $this->form_version
        ]
            ?? $this->form_version
            ?? FormVersionService::currentWorkPermit();
    }
}