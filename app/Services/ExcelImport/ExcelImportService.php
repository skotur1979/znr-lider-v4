<?php

namespace App\Services\ExcelImport;

use App\Filament\Resources\Chemicals\ChemicalResource;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Fires\FireResource;
use App\Filament\Resources\Machines\MachineResource;
use App\Filament\Resources\Miscellaneouses\MiscellaneousResource;
use App\Filament\Resources\PPEEquipment\PPEEquipmentResource;
use App\Filament\Resources\PPELogs\PPELogResource;
use App\Imports\ChemicalsImport;
use App\Imports\EmployeesPreviewImport;
use App\Imports\FiresImport;
use App\Imports\MachinesImport;
use App\Imports\MiscellaneousImport;
use App\Imports\PPEEquipmentPreviewImport;
use App\Imports\PPELogsPreviewImport;
use App\Models\Category;
use App\Models\Chemical;
use App\Models\Employee;
use App\Models\EmployeeCertificate;
use App\Models\Fire;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\PPEEquipment;
use App\Models\PPELog;
use App\Services\ActivityLogger;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Maatwebsite\Excel\Facades\Excel;

class ExcelImportService
{
    private function definition(string $module): array
    {
        return match ($module) {
            'machines' => [
                'model' => Machine::class,
                'resource' => MachineResource::class,
                'label' => 'Radna oprema',
            ],

            'fires' => [
                'model' => Fire::class,
                'resource' => FireResource::class,
                'label' => 'Vatrogasni aparati',
            ],

            'miscellaneous' => [
                'model' => Miscellaneous::class,
                'resource' => MiscellaneousResource::class,
                'label' => 'Ostala ispitivanja',
            ],

            'chemicals' => [
                'model' => Chemical::class,
                'resource' => ChemicalResource::class,
                'label' => 'Kemikalije',
            ],

            'employees' => [
                'model' => Employee::class,
                'resource' => EmployeeResource::class,
                'label' => 'Zaposlenici',
            ],

            'ppe_equipment' => [
                'model' => PPEEquipment::class,
                'resource' => PPEEquipmentResource::class,
                'label' => 'Registar OZO',
                'permission_module' => 'ppe_logs',
            ],

            'ppe_logs' => [
                'model' => PPELog::class,
                'resource' => PPELogResource::class,
                'label' => 'Upisnik OZO',
                'permission_module' => 'ppe_logs',
            ],

            default => throw new InvalidArgumentException(
                'Modul nije podržan.'
            ),
        };
    }

    private function sessionKey(string $module): string
    {
        $this->definition($module);

        return 'excel_import.preview.' . $module;
    }

    public function preview(
        string $module,
        string $fullPath
    ): ImportPreviewResult {
        $user = $this->authorizeImport($module);

        if (! is_file($fullPath)) {
            throw new DomainException(
                'Excel datoteka nije pronađena.'
            );
        }

        $result = new ImportPreviewResult();

        $import = match ($module) {
            'machines' => new MachinesImport($result),
            'fires' => new FiresImport($result),
            'miscellaneous' => new MiscellaneousImport($result),
            'chemicals' => new ChemicalsImport($result),
            'employees' => new EmployeesPreviewImport($result),

            'ppe_equipment' => new PPEEquipmentPreviewImport(
                (int) $user->ownerId(),
                $result
            ),

            'ppe_logs' => new PPELogsPreviewImport(
                (int) $user->ownerId(),
                $result
            ),

            default => throw new InvalidArgumentException(
                'Modul nije podržan za pregled uvoza.'
            ),
        };

        /*
         * Samo kod pregleda kemikalija potrebno je
         * učitati i podatke o umetnutim slikama.
         *
         * U read-only načinu Excel reader može
         * zanemariti slike piktograma.
         *
         * Postavku vraćamo odmah nakon pregleda
         * kako ne bi utjecala na druge module.
         */
        if ($module === 'chemicals') {
            $originalReadOnly = config(
                'excel.imports.read_only',
                true
            );

            config([
                'excel.imports.read_only' => false,
            ]);

            try {
                Excel::import(
                    $import,
                    $fullPath
                );
            } finally {
                config([
                    'excel.imports.read_only' =>
                        $originalReadOnly,
                ]);
            }
        } else {
            Excel::import(
                $import,
                $fullPath
            );
        }

        return $result;
    }

    public function prepare(
        string $module,
        string $fullPath
    ): string {
        $user = $this->authorizeImport($module);

        session()->forget($this->sessionKey($module));

        $fileHash = $this->fileHash($fullPath);

        $result = $this->preview(
            $module,
            $fullPath
        );

        $token = (string) Str::uuid();

        $issues = array_values(
            array_filter(
                $result->rows(),
                fn (array $row): bool =>
                    in_array(
                        $row['status'],
                        [
                            'duplicate',
                            'error',
                            'file_error',
                        ],
                        true
                    )
            )
        );

        $preview = [
            'token' => $token,
            'module' => $module,
            'user_id' => (int) $user->id,
            'owner_id' => (int) $user->ownerId(),
            'file_hash' => $fileHash,
            'fingerprint' => $result->fingerprint(),
            'summary' => $result->summary(),
            'issues' => array_slice($issues, 0, 200),
            'issue_count' => count($issues),
            'expires_at' => now()
                ->addMinutes(15)
                ->timestamp,
        ];

        if ($module === 'employees') {
            $preview['certificate_summary'] =
                $result->certificateSummary();
        }

        /*
         * Dodatna informacija za Upisnik OZO.
         * Broj ručno definiranih zaduženja koja
         * zahtijevaju stvaranje ili ažuriranje.
         */
        if ($module === 'ppe_logs') {
            $preview['manual_equipment_count'] =
                collect($result->operations())
                    ->filter(
                        fn (array $operation): bool =>
                            in_array(
                                $operation['type'],
                                ['create', 'update'],
                                true
                            )
                            && (
                                $operation['context']['manual_equipment']
                                ?? false
                            )
                    )
                    ->count();
        }

        session()->put(
            $this->sessionKey($module),
            $preview
        );

        return $token;
    }

    public function current(
        ?string $token,
        string $module = 'machines'
    ): ?array {
        $definition = $this->definition($module);

        $resource = $definition['resource'];

        /*
         * Registar OZO koristi ppe_logs
         * kao ključ korisničkih ovlasti.
         */
        $permissionModule =
            $definition['permission_module']
            ?? $module;

        $user = Auth::user();

        $preview = session()->get(
            $this->sessionKey($module)
        );

        if (
            ! $user
            || ! $token
            || ! is_array($preview)
            || $user->isSuperAdmin()
            || ! $resource::canCreate()
            || ! $user->hasModulePermission(
                $permissionModule,
                'create'
            )
            || (
                in_array(
                    $module,
                    [
                        'miscellaneous',
                        'chemicals',
                        'ppe_equipment',
                        'ppe_logs',
                    ],
                    true
                )
                && (
                    ! $resource::allowsModulePermission(
                        'update'
                    )
                    || ! $user->hasModulePermission(
                        $permissionModule,
                        'update'
                    )
                )
            )
            || ($preview['module'] ?? null) !== $module
        ) {
            return null;
        }

        if (
            ! hash_equals(
                (string) $preview['token'],
                $token
            )
            || (int) $preview['user_id']
                !== (int) $user->id
            || (int) $preview['owner_id']
                !== (int) $user->ownerId()
            || (int) $preview['expires_at']
                < now()->timestamp
        ) {
            return null;
        }

        return $preview;
    }

    public function confirm(
        string $module,
        string $fullPath,
        ?string $token,
        string $mode
    ): array {
        $user = $this->authorizeImport($module);

        $definition = $this->definition($module);
        $model = $definition['model'];
        $resource = $definition['resource'];

        if (
            ! in_array(
                $mode,
                [
                    'new_only',
                    'new_and_update',
                ],
                true
            )
        ) {
            throw new DomainException(
                'Neispravan način uvoza.'
            );
        }

        if (
            $mode === 'new_and_update'
            && ! $resource::allowsModulePermission(
                'update'
            )
        ) {
            abort(403);
        }

        if (
            $module === 'employees'
            && $mode === 'new_and_update'
            && ! $user->hasModulePermission(
                'employees',
                'update'
            )
        ) {
            abort(403);
        }

        $preview = $this->current($token, $module);

        if (
            ! $preview
            || $preview['module'] !== $module
        ) {
            throw new DomainException(
                'Pregled je istekao. Ponovno učitajte Excel datoteku.'
            );
        }

        if (
            ! hash_equals(
                $preview['file_hash'],
                $this->fileHash($fullPath)
            )
        ) {
            throw new DomainException(
                'Excel datoteka je promijenjena. Ponovite pregled.'
            );
        }

        $ownerId = (int) $user->ownerId();

        $counts = DB::transaction(
            function () use (
                $module,
                $fullPath,
                $preview,
                $ownerId,
                $mode,
                $definition,
                $model,
                $resource
            ): array {
                /*
                 * Serijalizacija potvrđenih uvoza
                 * unutar iste organizacije.
                 */
                $owner = DB::table('users')
                    ->where('id', $ownerId)
                    ->lockForUpdate()
                    ->first();

                if (! $owner) {
                    throw new DomainException(
                        'Organizacija nije pronađena.'
                    );
                }

                /*
                 * Ostala ispitivanja imaju povezane kategorije.
                 * Zaključavamo kategorije prije ponovnog pregleda.
                 */
                $createdCategoryIds = [];

                if ($module === 'miscellaneous') {
                    Category::query()
                        ->where('user_id', $ownerId)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get(['id']);
                }

                /*
                 * Zaključavanje postojećih zapisa
                 * tijekom provjere i spremanja.
                 *
                 * Registar OZO ne koristi SoftDeletes.
                 * Deaktivirani zapisi ostaju u istoj tablici
                 * i razlikuju se preko is_active.
                 */
                $recordQuery = $module === 'ppe_equipment'
                    ? $model::query()
                    : $model::withTrashed();

                $recordQuery
                    ->where('user_id', $ownerId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id']);

                /*
                 * Zaposlenici imaju povezane certifikate.
                 * Zaključavamo samo certifikate zaposlenika
                 * trenutačne organizacije.
                 */
                if ($module === 'employees') {
                    EmployeeCertificate::query()
                        ->whereIn(
                            'employee_id',
                            Employee::withTrashed()
                                ->where('user_id', $ownerId)
                                ->select('id')
                        )
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get(['id']);
                }

                /*
                 * Upisnik OZO ovisi o zaposlenicima,
                 * Registru OZO i pojedinačnim zaduženjima.
                 */
                if ($module === 'ppe_logs') {
                    PPELogsPreviewImport::lockRelatedRecords(
                        $ownerId
                    );
                }

                /*
                 * Ponovna provjera svih podataka.
                 */
                $result = $this->preview(
                    $module,
                    $fullPath
                );

                if (
                    ! hash_equals(
                        $preview['fingerprint'],
                        $result->fingerprint()
                    )
                ) {
                    throw new DomainException(
                        'Podaci su promijenjeni nakon pregleda. Ponovite pregled prije uvoza.'
                    );
                }

                $summary = $result->summary();

                if ($summary['file_errors'] > 0) {
                    throw new DomainException(
                        'Excel datoteka ima neispravnu strukturu.'
                    );
                }

                $counts = [
                    'created' => 0,
                    'updated' => 0,
                    'unchanged' => $summary['unchanged'],
                    'skipped' =>
                        $summary['duplicates']
                        + $summary['errors'],
                ];

                if ($module === 'employees') {
                    $counts['certificates_created'] = 0;
                    $counts['certificates_updated'] = 0;
                    $counts['certificates_unchanged'] = 0;
                }

                /*
                 * Kod Upisnika OZO brojimo pojedinačna
                 * zaduženja, uz dodatnu statistiku
                 * kreiranih i ažuriranih roditeljskih zapisa.
                 */
                $ppeLogsImport = null;

                if ($module === 'ppe_logs') {
                    $counts['logs_created'] = 0;
                    $counts['logs_updated'] = 0;
                    $counts['manual_equipment'] = 0;

                    $ppeLogsImport =
                        new PPELogsPreviewImport(
                            $ownerId,
                            $result
                        );
                }

                foreach (
                    $result->operations() as $operation
                ) {
                    /*
                     * Zaposlenici se spremaju zajedno sa
                     * svojim dodatnim certifikatima.
                     */
                    if ($module === 'employees') {
                        $this->applyEmployeeOperation(
                            $operation,
                            $ownerId,
                            $mode,
                            $counts
                        );

                        continue;
                    }

                    /*
                     * Upisnik OZO ima roditeljske zapise
                     * i pojedinačna zaduženja.
                     *
                     * Zasebna obrada čuva potpise,
                     * vlasništvo i postojeće relacije.
                     */
                    if ($module === 'ppe_logs') {
                        $ppeLogsImport->applyOperation(
                            $operation,
                            $mode,
                            $counts
                        );

                        continue;
                    }

                    if ($operation['type'] === 'create') {
                        $data = $operation['data'];

                        if (
                            (int) $data['user_id']
                            !== $ownerId
                        ) {
                            abort(403);
                        }

                        /*
                         * Kategoriju kreiramo tek tijekom potvrde.
                         * Sve je unutar zajedničke transakcije.
                         */
                        if ($module === 'miscellaneous') {
                            $data['category_id'] =
                                $this->resolveMiscellaneousCategory(
                                    $operation,
                                    $ownerId,
                                    $createdCategoryIds
                                );
                        }

                        /*
                         * Završna zaštita od duplikata,
                         * uključujući arhivirane zapise
                         * kod modula koji koriste SoftDeletes.
                         */
                        $existing = match ($module) {
                            'machines' => MachinesImport::identityQuery(
                                $ownerId,
                                $data['name'],
                                $data['factory_number'] ?? null,
                                $data['report_number'] ?? null
                            )
                                ->withTrashed()
                                ->lockForUpdate()
                                ->first(),

                            'fires' => FiresImport::identityQuery(
                                $ownerId,
                                $data['factory_number_year_of_production'],
                                $data['serial_label_number']
                            )
                                ->lockForUpdate()
                                ->first(),

                            'miscellaneous' => MiscellaneousImport::identityQuery(
                                $ownerId,
                                (int) $data['category_id'],
                                $data['name'],
                                $data['report_number'] ?? null
                            )
                                ->withTrashed()
                                ->lockForUpdate()
                                ->first(),

                            'chemicals' => (new ChemicalsImport())
                                ->previewChemicalMatches(
                                    $data['product_name'],
                                    $data['cas_number'],
                                    true
                                )
                                ->first(),

                            /*
                             * Uključuje aktivnu i deaktiviranu
                             * opremu iste organizacije.
                             */
                            'ppe_equipment' => PPEEquipment::query()
                                ->where('user_id', $ownerId)
                                ->where('name', $data['name'])
                                ->lockForUpdate()
                                ->first(),
                        };

                        if ($existing) {
                            throw new DomainException(
                                'Pronađen je postojeći zapis. Ponovite pregled.'
                            );
                        }

                        $model::create($data);

                        $counts['created']++;

                        continue;
                    }

                    if ($operation['type'] === 'update') {
                        if ($mode === 'new_only') {
                            $counts['skipped']++;

                            continue;
                        }

                        $record = $model::query()
                            ->where('user_id', $ownerId)
                            ->whereKey($operation['id'])
                            ->lockForUpdate()
                            ->first();

                        if (
                            ! $record
                            || ! $resource::canEdit(
                                $record
                            )
                        ) {
                            abort(403);
                        }

                        if (
                            $record->getRawOriginal()
                            !== $operation['original']
                        ) {
                            throw new DomainException(
                                'Postojeći zapis je promijenjen. Ponovite pregled.'
                            );
                        }

                        /*
                         * Vatrogasni aparati: provjeri oba konačna broja
                         * prije upisa, uključujući arhivirane zapise.
                         */
                        if ($module === 'fires') {
                            $data = $operation['data'];

                            $factory = $data['factory_number_year_of_production']
                                ?? $record->factory_number_year_of_production;

                            $serial = $data['serial_label_number']
                                ?? $record->serial_label_number;

                            $conflict = FiresImport::identityQuery(
                                $ownerId,
                                $factory,
                                $serial
                            )
                                ->where(
                                    'id',
                                    '<>',
                                    $record->getKey()
                                )
                                ->lockForUpdate()
                                ->first();

                            if ($conflict) {
                                throw new DomainException(
                                    'Identifikator aparata već postoji. Ponovite pregled.'
                                );
                            }
                        }

                        /*
                         * Za Ostala ispitivanja ponovno provjeravamo
                         * pripadnost kategorije istoj organizaciji.
                         */
                        if ($module === 'miscellaneous') {
                            $category = Category::query()
                                ->where('user_id', $ownerId)
                                ->whereKey($record->category_id)
                                ->lockForUpdate()
                                ->first();

                            if (! $category) {
                                throw new DomainException(
                                    'Kategorija zapisa je promijenjena. Ponovite pregled.'
                                );
                            }
                        }

                        /*
                         * Registar OZO:
                         *
                         * Excel ažuriranjem dopuštamo samo
                         * promjenu norme i roka uporabe.
                         *
                         * Vlasništvo, naziv, status i prilozi
                         * moraju ostati nepromijenjeni.
                         */
                        if ($module === 'ppe_equipment') {
                            $data = array_intersect_key(
                                $operation['data'],
                                array_flip([
                                    'standard',
                                    'duration_months',
                                ])
                            );

                            if ($data === []) {
                                throw new DomainException(
                                    'Neispravan plan ažuriranja OZO zapisa.'
                                );
                            }

                            $record->update($data);
                        } else {
                            $record->update(
                                $operation['data']
                            );
                        }

                        $counts['updated']++;
                    }

                    /*
                     * Nepromijenjeni zapisi već su
                     * uračunati u statistiku pregleda.
                     */
                }

                /*
                 * Zapis aktivnosti nastaje samo
                 * tijekom stvarnog uvoza.
                 */
                ActivityLogger::import(
                    module: $definition['label'],
                    created: $counts['created'],
                    updated: $counts['updated'],
                    unchanged: $counts['unchanged'],
                    skipped: $counts['skipped']
                );

                return $counts;
            }
        );

        session()->forget($this->sessionKey($module));

        return $counts;
    }

    /*
    |--------------------------------------------------------------------------
    | Employees and employee certificates
    |--------------------------------------------------------------------------
    */

    private function applyEmployeeOperation(
        array $operation,
        int $ownerId,
        string $mode,
        array &$counts
    ): void {
        $type = $operation['type'];

        $context = $operation['context'] ?? [];

        $identity = $context['identity'] ?? null;

        if (! is_array($identity)) {
            throw new DomainException(
                'Nedostaje identifikator zaposlenika.'
            );
        }

        if (
            $type === 'update'
            && $mode === 'new_only'
        ) {
            $counts['skipped']++;

            return;
        }

        $import = new EmployeesPreviewImport();

        $matched = $import->resolveEmployee(
            $identity,
            true
        );

        if ($type === 'create') {
            $data = $operation['data'];

            if (
                (int) ($data['user_id'] ?? 0)
                    !== $ownerId
                || ! EmployeeResource::canCreate()
                || ! Auth::user()?->hasModulePermission(
                    'employees',
                    'create'
                )
            ) {
                abort(403);
            }

            if ($matched) {
                throw new DomainException(
                    'Zaposlenik već postoji. Ponovite pregled.'
                );
            }

            $employee = Employee::create($data);

            $this->applyEmployeeCertificates(
                $employee,
                $context,
                $counts
            );

            $counts['created']++;

            return;
        }

        if (
            ! in_array(
                $type,
                ['update', 'unchanged'],
                true
            )
        ) {
            throw new DomainException(
                'Nepoznata operacija uvoza zaposlenika.'
            );
        }

        $employee = Employee::query()
            ->where('user_id', $ownerId)
            ->whereKey($operation['id'])
            ->lockForUpdate()
            ->first();

        if (! $employee) {
            throw new DomainException(
                'Zaposlenik više nije dostupan. Ponovite pregled.'
            );
        }

        if (
            ! $matched
            || (int) $matched->getKey()
                !== (int) $employee->getKey()
        ) {
            throw new DomainException(
                'Identitet zaposlenika je promijenjen. Ponovite pregled.'
            );
        }

        if (
            $employee->getRawOriginal()
                !== $operation['original']
        ) {
            throw new DomainException(
                'Podaci zaposlenika promijenjeni su nakon pregleda.'
            );
        }

        if ($type === 'update') {
            if (
                ! EmployeeResource::canEdit(
                    $employee
                )
                || ! Auth::user()?->hasModulePermission(
                    'employees',
                    'update'
                )
            ) {
                abort(403);
            }

            $data = $operation['data'];

            /*
             * Vlasništvo i PDF prilozi
             * ne smiju se mijenjati Excel importom.
             */
            unset(
                $data['user_id'],
                $data['pdf']
            );

            if ($data !== []) {
                $employee->update($data);
            }
        } elseif (
            collect($context['certificates'] ?? [])
                ->contains(
                    fn (array $certificate): bool =>
                        $certificate['type'] !== 'unchanged'
                )
        ) {
            throw new DomainException(
                'Neispravan plan nepromijenjenog zaposlenika.'
            );
        }

        $this->applyEmployeeCertificates(
            $employee,
            $context,
            $counts
        );

        if ($type === 'update') {
            $counts['updated']++;
        }

        /*
         * Nepromijenjeni zaposlenici već su uračunati
         * u početnu statistiku pregleda.
         */
    }

    private function applyEmployeeCertificates(
        Employee $employee,
        array $context,
        array &$counts
    ): void {
        $existing = $employee->certificates()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $snapshot = $existing
            ->map(
                fn (EmployeeCertificate $certificate): array =>
                    $certificate->getRawOriginal()
            )
            ->values()
            ->all();

        if (
            $snapshot
                !== ($context['certificate_snapshot'] ?? [])
        ) {
            throw new DomainException(
                'Certifikati zaposlenika promijenjeni su nakon pregleda. Ponovite pregled.'
            );
        }

        foreach (
            $context['certificates'] ?? []
            as $operation
        ) {
            if ($operation['type'] === 'create') {
                $data = $operation['data'];

                unset($data['employee_id']);

                $employee->certificates()
                    ->create($data);

                $counts['certificates_created']++;

                continue;
            }

            $certificate = $employee->certificates()
                ->whereKey($operation['id'])
                ->lockForUpdate()
                ->first();

            if (
                ! $certificate
                || $certificate->getRawOriginal()
                    !== $operation['original']
            ) {
                throw new DomainException(
                    'Postojeći certifikat je promijenjen. Ponovite pregled.'
                );
            }

            if ($operation['type'] === 'unchanged') {
                $counts['certificates_unchanged']++;

                continue;
            }

            if ($operation['type'] !== 'update') {
                throw new DomainException(
                    'Nepoznata operacija uvoza certifikata.'
                );
            }

            $data = $operation['data'];

            unset(
                $data['employee_id'],
                $data['title']
            );

            if ($data !== []) {
                $certificate->update($data);
            }

            $counts['certificates_updated']++;
        }
    }

    /**
     * Razrješavanje kategorije samo pri potvrdi uvoza.
     *
     * Ako kategorija tijekom pregleda nije postojala,
     * smijemo je kreirati samo uz CREATE ovlast.
     * Ista kategorija smije se ponovno koristiti unutar
     * ove transakcije, ali ne smije neprimjetno nastati
     * izvan nje nakon ponovnog pregleda.
     */
    private function resolveMiscellaneousCategory(
        array $operation,
        int $ownerId,
        array &$createdCategoryIds
    ): int {
        $name = $operation['context']['category_name'] ?? null;

        if (
            ! is_string($name)
            || trim($name) === ''
            || mb_strlen($name) > 256
        ) {
            throw new DomainException(
                'Kategorija ispitivanja nije ispravna.'
            );
        }

        $plannedId = $operation['data']['category_id'] ?? null;

        $category = Category::query()
            ->where('user_id', $ownerId)
            ->where('name', $name)
            ->lockForUpdate()
            ->first();

        if ($plannedId !== null) {
            if (
                ! $category
                || (int) $category->getKey() !== (int) $plannedId
            ) {
                throw new DomainException(
                    'Kategorija je promijenjena nakon pregleda.'
                );
            }

            return (int) $category->getKey();
        }

        $user = Auth::user();

        if (
            ! $user
            || (int) $user->ownerId() !== $ownerId
            || ! $user->hasModulePermission('categories', 'create')
        ) {
            abort(403);
        }

        if ($category) {
            if (
                ! isset(
                    $createdCategoryIds[
                        (int) $category->getKey()
                    ]
                )
            ) {
                throw new DomainException(
                    'Kategorija je kreirana nakon pregleda. Ponovite pregled.'
                );
            }

            return (int) $category->getKey();
        }

        $category = Category::create([
            'user_id' => $ownerId,
            'name' => $name,
        ]);

        $id = (int) $category->getKey();

        $createdCategoryIds[$id] = true;

        return $id;
    }

    private function authorizeImport(
        string $module
    ) {
        $definition = $this->definition($module);

        $resource = $definition['resource'];

        $permissionModule =
            $definition['permission_module']
            ?? $module;

        $user = Auth::user();

        if (
            ! $user
            || $user->isSuperAdmin()
            || (int) $user->ownerId() <= 0
            || ! $resource::canCreate()
            || ! $user->hasModulePermission(
                $permissionModule,
                'create'
            )
            || (
                in_array(
                    $module,
                    [
                        'miscellaneous',
                        'chemicals',
                        'ppe_equipment',
                        'ppe_logs',
                    ],
                    true
                )
                && (
                    ! $resource::allowsModulePermission('update')
                    || ! $user->hasModulePermission(
                        $permissionModule,
                        'update'
                    )
                )
            )
        ) {
            abort(403);
        }

        return $user;
    }

    private function fileHash(
        string $fullPath
    ): string {
        if (! is_file($fullPath)) {
            throw new DomainException(
                'Excel datoteka nije pronađena.'
            );
        }

        $hash = hash_file(
            'sha256',
            $fullPath
        );

        if ($hash === false) {
            throw new DomainException(
                'Excel datoteku nije moguće provjeriti.'
            );
        }

        return $hash;
    }
}