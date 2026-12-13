<?php

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Validation\ValidationException;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    public const MAX_SUBUSERS_PER_ORGANIZATION = 5;

    /**
     * Moduli za koje glavni korisnik organizacije može
     * određivati granularne dozvole svojim podkorisnicima.
     */
    public const CONTROLLED_MODULES = [
        'observations' => 'Zapažanja',
        'inspections' => 'Nadzori',
        'employees' => 'Zaposlenici',
        'chemicals' => 'Kemikalije',
        'machines' => 'Radna oprema',
        'fires' => 'Vatrogasni aparati',
        'waste_tracking_forms' => 'Prateći listovi',
        'miscellaneous' => 'Ostala ispitivanja',
        'categories' => 'Kategorije ispitivanja',
        'work_locations' => 'Lokacije i Gradilišta',

        // Testiranje
        'tests' => 'Testovi',
        'questions' => 'Pitanja',
        'answers' => 'Odgovori',
    ];

    /**
     * Dozvole koje koristimo u kontroliranim modulima.
     */
    public const MODULE_PERMISSION_ACTIONS = [
        'view' => 'Pregled',
        'create' => 'Dodavanje',
        'update' => 'Uređivanje',
        'delete' => 'Brisanje',
    ];

    protected $fillable = [
        'name',
        'organization_name',
        'email',
        'password',
        'is_admin',
        'role',
        'quick_actions',
        'module_permissions',
        'parent_user_id',
        'can_manage_subusers',
        'is_active',
        'daily_status_email_enabled',
        'weekly_status_email_enabled',
        'cookies_version',
        'dpa_version',
        'security_version',
        'retention_version',
        'cookies_accepted_at',
        'dpa_accepted_at',
        'security_accepted_at',
        'retention_accepted_at',
        'accepted_terms_at',
        'accepted_privacy_at',
        'terms_version',
        'privacy_version',
        'newsletter_opt_in',
        'legal_consent_withdrawn_at',
        'legal_consent_withdrawn_reason',
        'account_deletion_requested_at',
        'account_deletion_reason',
        'account_status',
        'gdpr_request_status',
        'gdpr_request_processed_at',
        'last_activity_at',
        'storage_quota_mb',
        'email_2fa_code_hash',
        'email_2fa_expires_at',
        'email_2fa_verified_at',
        'email_2fa_enabled',
        'reminder_30_days_enabled',
        'reminder_14_days_enabled',
        'reminder_7_days_enabled',
        'reminder_overdue_enabled',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'email_2fa_code_hash',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'quick_actions' => 'array',
            'module_permissions' => 'array',
            'can_manage_subusers' => 'boolean',
            'is_active' => 'boolean',
            'daily_status_email_enabled' => 'boolean',
            'weekly_status_email_enabled' => 'boolean',
            'accepted_terms_at' => 'datetime',
            'accepted_privacy_at' => 'datetime',
            'newsletter_opt_in' => 'boolean',
            'cookies_accepted_at' => 'datetime',
            'dpa_accepted_at' => 'datetime',
            'security_accepted_at' => 'datetime',
            'retention_accepted_at' => 'datetime',
            'legal_consent_withdrawn_at' => 'datetime',
            'account_deletion_requested_at' => 'datetime',
            'deleted_at' => 'datetime',
            'storage_quota_mb' => 'integer',
            'gdpr_request_processed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'email_2fa_expires_at' => 'datetime',
            'email_2fa_verified_at' => 'datetime',
            'email_2fa_enabled' => 'boolean',
            'reminder_30_days_enabled' => 'boolean',
            'reminder_14_days_enabled' => 'boolean',
            'reminder_7_days_enabled' => 'boolean',
            'reminder_overdue_enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        /*
        * Centralni structural integrity za Users tenant hijerarhiju.
        *
        * Ova pravila moraju vrijediti neovisno o tome
        * dolazi li promjena iz Filamenta, budućeg API-ja
        * ili drugog dijela aplikacije.
        */
        static::saving(function (User $user): void {
            /*
            * Superadmin nikada nema parenta.
            */
            if ($user->isSuperAdmin()) {
                if ($user->parent_user_id !== null) {
                    throw ValidationException::withMessages([
                        'parent_user_id' =>
                            'Superadmin ne može pripadati drugom korisniku.',
                    ]);
                }

                return;
            }

            /*
            * Glavni korisnik organizacije uvijek je
            * root tenant zapis.
            */
            if ($user->isOrgAdmin()) {
                if ($user->parent_user_id !== null) {
                    throw ValidationException::withMessages([
                        'parent_user_id' =>
                            'Glavni korisnik organizacije ne može imati nadređenog korisnika.',
                    ]);
                }

                return;
            }

            /*
            * Podkorisnik mora pripadati stvarnom
            * org_admin korisniku.
            */
            if ($user->isOrgUser()) {
                $parentId =
                    (int) ($user->parent_user_id ?? 0);

                if (
                    $parentId <= 0
                    || (
                        $user->exists
                        && $parentId === (int) $user->id
                    )
                ) {
                    throw ValidationException::withMessages([
                        'parent_user_id' =>
                            'Podkorisnik mora pripadati glavnom korisniku organizacije.',
                    ]);
                }

                $owner =
                    User::withTrashed()
                        ->find($parentId);

                if (
                    ! $owner
                    || ! $owner->isOrgAdmin()
                    || $owner->trashed()
                ) {
                    throw ValidationException::withMessages([
                        'parent_user_id' =>
                            'Odabrani glavni korisnik organizacije nije valjan.',
                    ]);
                }
            }
        });

        /*
        * Org admin koji već ima podkorisnike
        * ne smije se pretvoriti u podkorisnika
        * ili drugu ulogu.
        */
        static::updating(function (User $user): void {
            $originalRole =
                (string) $user->getOriginal('role');

            if (
                $originalRole === 'org_admin'
                && $user->role !== 'org_admin'
                && $user->subusers()
                    ->withTrashed()
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'role' =>
                        'Glavnom korisniku koji ima podkorisnike nije moguće promijeniti ulogu.',
                ]);
            }

            /*
            * Anonimiziranje tenant ownera dok još
            * postoje podkorisnici također nije dopušteno.
            */
            if (
                $user->isOrgAdmin()
                && $user->isDirty('account_status')
                && $user->account_status === 'anonymized'
                && $user->subusers()
                    ->withTrashed()
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'account_status' =>
                        'Glavni korisnik s postojećim podkorisnicima ne može se anonimizirati.',
                ]);
            }
        });

        /*
        * Soft delete i force delete organizacijskog ownera
        * blokirani su dok god postoje podkorisnici.
        */
        static::deleting(function (User $user): void {
            if ($user->isSuperAdmin()) {
                throw ValidationException::withMessages([
                    'user' =>
                        'Superadmin se ne može izbrisati.',
                ]);
            }

            if (
                $user->isOrgAdmin()
                && $user->subusers()
                    ->withTrashed()
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'user' =>
                        'Glavni korisnik organizacije ne može se arhivirati ili izbrisati dok postoje podkorisnici.',
                ]);
            }
        });
    }

    /**
     * Pristup Filament panelu.
     *
     * Deaktivirani korisnik ne smije pristupiti aplikaciji
     * bez obzira na svoju ulogu.
     */
    /**
     * Centralna provjera smije li korisnički račun
     * pristupiti aplikaciji.
     *
     * Koristi se za Filament, a kasnije istu provjeru
     * koristimo i za API autentikaciju.
     */
    public function canAccessApplication(): bool
    {
        /*
        * Arhivirani ili deaktivirani korisnik
        * nema pristup.
        */
        if (
            $this->trashed()
            || ! $this->is_active
        ) {
            return false;
        }

        /*
        * Aktivni superadmin.
        */
        if ($this->isSuperAdmin()) {
            return true;
        }

        /*
        * Aktivni glavni korisnik organizacije.
        */
        if ($this->isOrgAdmin()) {
            return true;
        }

        /*
        * Sve druge/nepoznate uloge fail closed.
        */
        if (! $this->isOrgUser()) {
            return false;
        }

        /*
        * Podkorisnik mora imati valjanog,
        * aktivnog i nearhiviranog org_admin ownera.
        */
        $parentId =
            (int) ($this->parent_user_id ?? 0);

        if ($parentId <= 0) {
            return false;
        }

        $owner =
            self::withTrashed()
                ->find($parentId);

        if (! $owner) {
            return false;
        }

        return $owner->isOrgAdmin()
            && ! $owner->trashed()
            && (bool) $owner->is_active;
    }

    /**
     * Filament koristi istu centralnu provjeru
     * kao i budući API.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->canAccessApplication();
    }

    public function isSuperAdmin(): bool
    {
        return (bool) ($this->is_admin ?? false)
            || in_array(
                $this->role,
                [
                    'admin',
                    'super_admin',
                    'superadmin',
                ],
                true
            );
    }

    public function isOrgAdmin(): bool
    {
        return $this->role === 'org_admin';
    }

    public function isOrgUser(): bool
    {
        return $this->role === 'org_user';
    }

    public function isAdmin(): bool
    {
        return $this->isSuperAdmin();
    }

    /**
     * CENTRALNA MULTI-TENANT LOGIKA.
     *
     * Glavni korisnik:
     * ownerId() = vlastiti ID
     *
     * Podkorisnik:
     * ownerId() = ID glavnog korisnika
     */
    public function ownerId(): int
    {
        return $this->parent_user_id ?: $this->id;
    }

    /**
     * Glavni korisnik organizacije.
     */
    public function owner(): self
    {
        if (
            $this->parent_user_id
            && $this->parentUser
        ) {
            return $this->parentUser;
        }

        return $this;
    }

    /**
     * Broj podkorisnika organizacije.
     */
    public function subusersCountForLimit(): int
    {
        return self::query()
            ->where(
                'parent_user_id',
                $this->ownerId()
            )
            ->where(
                'role',
                'org_user'
            )
            ->withoutTrashed()
            ->count();
    }

    public function canAddMoreSubusers(): bool
    {
        return $this->subusersCountForLimit()
            < self::MAX_SUBUSERS_PER_ORGANIZATION;
    }

    public function subusersLimitText(): string
    {
        return $this->subusersCountForLimit()
            . ' / '
            . self::MAX_SUBUSERS_PER_ORGANIZATION;
    }

    public function remainingSubusers(): int
    {
        return max(
            0,
            self::MAX_SUBUSERS_PER_ORGANIZATION
                - $this->subusersCountForLimit()
        );
    }

    public function hasSubusersIncludingTrashed(): bool
    {
        return $this->subusers()
            ->withTrashed()
            ->exists();
    }
    /**
     * Moduli koje je superadmin omogućio cijeloj organizaciji.
     *
     * Podkorisnik koristi popis modula glavnog korisnika.
     *
     * Lokacije i radilišta dostupne su svim organizacijama.
     */
    public function moduleAccess(): array
    {
        if ($this->isSuperAdmin()) {
            return [];
        }

        $owner = $this->owner();

        $modules = is_array($owner->quick_actions)
            ? $owner->quick_actions
            : [];

        /*
        * Lokacije i radilišta dostupne su svim
        * organizacijama, ali njihovo korištenje
        * nije obavezno.
        *
        * Ne mijenjamo postojeće quick_actions
        * podatke spremljene u bazi.
        */

        if (
            ! in_array(
                'work_locations',
                $modules,
                true
            )
        ) {
            $modules[] = 'work_locations';
        }

        return $modules;
    }

    /**
     * Provjera je li organizaciji omogućen modul.
     */
    public function canAccessModule(
        string $moduleKey
    ): bool {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return in_array(
            $moduleKey,
            $this->moduleAccess(),
            true
        );
    }

    /**
     * Provjerava koristi li modul granularne
     * view/create/update/delete dozvole.
     */
    public static function isControlledModule(
        string $moduleKey
    ): bool {
        return array_key_exists(
            $moduleKey,
            self::CONTROLLED_MODULES
        );
    }

    /**
     * Sve dozvole za kontrolirani modul.
     */
    public static function fullModulePermissionSet(): array
    {
        return array_keys(
            self::MODULE_PERMISSION_ACTIONS
        );
    }
    /**
     * Dozvole koje se smiju dodijeliti podkorisniku.
     *
     * Podkorisnik može pregledavati i uređivati testove,
     * ali ne može samostalno stvarati ili brisati
     * cijele testove.
     *
     * Za pitanja i odgovore dopuštamo postojeći model
     * granularnih dozvola, uz daljnje provjere
     * vlasništva i povijesne upotrebe zapisa.
     */
    public static function subuserModulePermissionOptions(
        string $moduleKey
    ): array {
        if ($moduleKey === 'tests') {
            return [
                'view' => self::MODULE_PERMISSION_ACTIONS['view'],
                'update' => self::MODULE_PERMISSION_ACTIONS['update'],
            ];
        }

        return self::MODULE_PERMISSION_ACTIONS;
    }
    /**
     * Zadane dozvole novog podkorisnika.
     *
     * Za module Testovi, Pitanja i Odgovori zadano
     * dopuštamo samo pregled.
     *
     * Ostali moduli zadržavaju dosadašnje zadane
     * dozvole zbog kompatibilnosti.
     */
   public static function defaultModulePermissions(): array
    {
        $permissions = [];

        foreach (
            array_keys(self::CONTROLLED_MODULES)
            as $moduleKey
        ) {
            $permissions[$moduleKey] = in_array(
                $moduleKey,
                ['tests', 'questions', 'answers', 'work_locations'],
                true
            )
                ? ['view']
                : self::fullModulePermissionSet();
        }

        return $permissions;
    }

    /**
     * Dozvole spremljene za određeni modul.
     *
     * module_permissions = NULL:
     * stari korisnici zadržavaju puna prava
     * zbog kompatibilnosti prije uvođenja sustava.
     */
    public function permissionsForModule(
        string $moduleKey
    ): array {
    if (! self::isControlledModule($moduleKey)) {
        return self::fullModulePermissionSet();
    }
    /*
    * Lokacije i radilišta:
    *
    * Postojeći podkorisnici kojima još nisu
    * definirane ovlasti za novi modul imaju
    * zadano samo pravo pregleda.
    *
    * Ako je ključ izričito spremljen kao [],
    * korisnik nema nijednu dozvolu.
    */

    if (
        $moduleKey === 'work_locations'
        && (
            ! is_array($this->module_permissions)
            || ! array_key_exists(
                'work_locations',
                $this->module_permissions
            )
        )
    ) {
        return ['view'];
    }
    /*
    * Novi moduli Testiranje:
    *
    * Ako podkorisnik nema spremljene granularne
    * ovlasti za testove, pitanja ili odgovore,
    * dopuštamo mu samo pregled.
    *
    * Time postojeći korisnici ne dobivaju
    * automatski prava uređivanja ili brisanja.
    *
    * Ako je ključ izričito spremljen kao [],
    * korisnik nema nijednu dozvolu.
    */
    if (in_array(
        $moduleKey,
        ['tests', 'questions', 'answers'],
        true
    )) {
        if (
            ! is_array($this->module_permissions)
            || ! array_key_exists(
                $moduleKey,
                $this->module_permissions
            )
        ) {
            return ['view'];
        }
    }
    /*
    * Postojeća kompatibilnost za sve ostale
    * kontrolirane module ostaje nepromijenjena.
    */
    if ($this->module_permissions === null) {
        return self::fullModulePermissionSet();
    }

        /*
        * Kompatibilnost za postojeće podkorisnike.
        *
        * Fires je naknadno dodan među kontrolirane module.
        * Ako korisnik još nema spremljen ključ fires,
        * zadržava dosadašnja puna prava.
        *
        * Ako fires postoji, primjenjuju se spremljene
        * granularne dozvole.
        */
        if (
            $moduleKey === 'fires'
            && is_array($this->module_permissions)
            && ! array_key_exists(
                'fires',
                $this->module_permissions
            )
        ) {
            return self::fullModulePermissionSet();
        }

        $permissions =
            $this->module_permissions[$moduleKey]
            ?? [];

        if (! is_array($permissions)) {
            return [];
        }

        return array_values(
            array_intersect(
                $permissions,
                array_keys(
                    self::subuserModulePermissionOptions($moduleKey)
                )
            )
        );
    }

    /**
     * CENTRALNA provjera granularnih dozvola.
     *
     * Pravila:
     *
     * Superadmin:
     * - sva prava.
     *
     * Glavni korisnik:
     * - sva prava u modulima svoje organizacije.
     *
     * Podkorisnik:
     * - samo prava koja mu je dodijelio glavni korisnik.
     *
     * Nepoznata/neispravna uloga:
     * - nema prava (fail closed).
     */
    public function hasModulePermission(
        string $moduleKey,
        string $permission
    ): bool {
        /*
         * Nepoznata vrsta dozvole nikada nije dopuštena.
         */
        if (
            ! array_key_exists(
                $permission,
                self::MODULE_PERMISSION_ACTIONS
            )
        ) {
            return false;
        }

        /*
         * Superadmin.
         */
        if ($this->isSuperAdmin()) {
            return true;
        }

        /*
         * Organizacija prvo mora imati omogućen modul.
         */
        if (! $this->canAccessModule($moduleKey)) {
            return false;
        }
        /*
        * SIGURNOSNO PRAVILO ZA TESTOVE
        *
        * Podkorisnik nikada ne može samostalno
        * dodavati ili brisati cijele testove.
        *
        * To vrijedi neovisno o spremljenim
        * module_permissions podacima.
        *
        * Glavni korisnik organizacije i superadmin
        * zadržavaju svoja prava u odgovarajućem opsegu.
        */
        if (
            $this->isOrgUser()
            && $moduleKey === 'tests'
            && in_array(
                $permission,
                ['create', 'delete'],
                true
            )
        ) {
            return false;
        }
        /*
         * Granularne dozvole vrijede samo za
         * module navedene u CONTROLLED_MODULES.
         */
        if (! self::isControlledModule($moduleKey)) {
            return $this->isOrgAdmin()
                || $this->isOrgUser();
        }

        /*
         * Glavni korisnik ima sva prava
         * u svojoj organizaciji.
         */
        if ($this->isOrgAdmin()) {
            return true;
        }

        /*
         * Podkorisnik koristi spremljene dozvole.
         */
        if ($this->isOrgUser()) {
            return in_array(
                $permission,
                $this->permissionsForModule(
                    $moduleKey
                ),
                true
            );
        }

        /*
         * Fail closed.
         *
         * Ako korisnik nema jednu od poznatih uloga,
         * ne dopuštamo akciju.
         */
        return false;
    }

    public function canViewModuleRecords(
        string $moduleKey
    ): bool {
        return $this->hasModulePermission(
            $moduleKey,
            'view'
        );
    }

    public function canCreateModuleRecords(
        string $moduleKey
    ): bool {
        return $this->hasModulePermission(
            $moduleKey,
            'create'
        );
    }

    public function canUpdateModuleRecords(
        string $moduleKey
    ): bool {
        return $this->hasModulePermission(
            $moduleKey,
            'update'
        );
    }

    public function canDeleteModuleRecords(
        string $moduleKey
    ): bool {
        return $this->hasModulePermission(
            $moduleKey,
            'delete'
        );
    }

    /**
     * Glavni korisnik može dodavati podkorisnike
     * samo ako mu je to omogućio superadmin.
     */
    public function canCreateSubusers(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->isOrgAdmin()
            && $this->can_manage_subusers;
    }

    /**
     * Provjera prihvaćene pravne dokumentacije.
     */
    public function hasAcceptedCurrentLegalTerms(): bool
    {
        if ($this->legal_consent_withdrawn_at) {
            return false;
        }

        $required = [
            'terms' => [
                'accepted_at' => 'accepted_terms_at',
                'version_field' => 'terms_version',
                'config' => 'legal.terms_version',
            ],

            'privacy' => [
                'accepted_at' => 'accepted_privacy_at',
                'version_field' => 'privacy_version',
                'config' => 'legal.privacy_version',
            ],

            'cookies' => [
                'accepted_at' => 'cookies_accepted_at',
                'version_field' => 'cookies_version',
                'config' => 'legal.cookies_version',
            ],

            'dpa' => [
                'accepted_at' => 'dpa_accepted_at',
                'version_field' => 'dpa_version',
                'config' => 'legal.dpa_version',
            ],

            'security' => [
                'accepted_at' => 'security_accepted_at',
                'version_field' => 'security_version',
                'config' => 'legal.security_version',
            ],

            'retention' => [
                'accepted_at' => 'retention_accepted_at',
                'version_field' => 'retention_version',
                'config' => 'legal.retention_version',
            ],
        ];

        foreach ($required as $item) {
            if (! $this->{$item['accepted_at']}) {
                return false;
            }

            if (
                $this->{$item['version_field']}
                !== config($item['config'])
            ) {
                return false;
            }
        }

        return true;
    }

    public function hasRequestedAccountDeletion(): bool
    {
        return (bool)
            $this->account_deletion_requested_at;
    }

    public function parentUser(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'parent_user_id'
        );
    }

    public function subusers(): HasMany
    {
        return $this->hasMany(
            User::class,
            'parent_user_id'
        );
    }

    public function operationalLogs(): HasMany
    {
        return $this->hasMany(
            OperationalLog::class
        );
    }

    public function assignedObservations(): HasMany
    {
        return $this->hasMany(
            Observation::class,
            'responsible_user_id'
        );
    }

    public function legalAcceptances(): HasMany
    {
        return $this->hasMany(
            LegalAcceptance::class
        );
    }

    public function legalConsentWithdrawals(): HasMany
    {
        return $this->hasMany(
            LegalConsentWithdrawal::class
        );
    }

    public function sendPasswordResetNotification(
        $token
    ): void {
        $this->notify(
            new ResetPasswordNotification(
                $token
            )
        );
    }
}