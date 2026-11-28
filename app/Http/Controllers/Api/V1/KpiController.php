<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\KpiIndexRequest;
use App\Http\Resources\Api\V1\KpiApiResource;
use App\Models\Kpi;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KpiController extends Controller
{
    public function index(KpiIndexRequest $request): JsonResponse
    {
        $validated = $request->validated();

        [$month, $year] = $this->period($validated);

        $user = $request->user();

        $ownerId = $user->isSuperAdmin()
            ? null
            : (int) $user->ownerId();

        $query = $this->visibleQuery($user);

        /*
         * Pretraga KPI definicija.
         */
        $search = trim(
            (string) ($validated['search'] ?? '')
        );

        if ($search !== '') {
            $query->where(
                function (Builder $q) use ($search): void {
                    $q->where(
                        'kpis.name',
                        'like',
                        '%' . $search . '%'
                    )->orWhere(
                        'kpis.description',
                        'like',
                        '%' . $search . '%'
                    );
                }
            );
        }

        if (filled($validated['category'] ?? null)) {
            $query->where(
                'kpis.category',
                $validated['category']
            );
        }

        if (filled($validated['calculation_type'] ?? null)) {
            $query->where(
                'kpis.calculation_type',
                $validated['calculation_type']
            );
        }

        /*
         * Opcionalni boolean filteri.
         */
        foreach (
            ['is_active', 'show_on_dashboard']
            as $flag
        ) {
            if (
                array_key_exists($flag, $validated)
                && $validated[$flag] !== null
            ) {
                $query->where(
                    'kpis.' . $flag,
                    (bool) $validated[$flag]
                );
            }
        }

        /*
         * Učitavamo samo vrijednosti i ciljeve
         * organizacije prijavljenog korisnika.
         */
        $this->loadPeriodData(
            $query,
            $ownerId,
            $month,
            $year
        );

        $sort = $validated['sort']
            ?? 'sort_order';

        $direction = $validated['direction']
            ?? 'asc';

        $perPage = (int) (
            $validated['per_page'] ?? 25
        );

        $records = $query
            ->orderBy(
                'kpis.' . $sort,
                $direction
            )
            ->orderBy('kpis.id')
            ->paginate($perPage);

        $data = collect($records->items())
            ->map(
                fn (Kpi $kpi): array =>
                    (new KpiApiResource(
                        $kpi,
                        $month,
                        $year,
                        $ownerId
                    ))->resolve($request)
            )
            ->values()
            ->all();

        return response()->json([
            'data' => $data,

            'meta' => [
                'current_page' =>
                    $records->currentPage(),

                'per_page' =>
                    $records->perPage(),

                'total' =>
                    $records->total(),

                'last_page' =>
                    $records->lastPage(),

                'month' => $month,

                'year' => $year,
            ],
        ]);
    }

    public function show(
        Request $request,
        int $kpi
    ): JsonResponse {
        /*
         * Ista validacija razdoblja kao na listi.
         */
        $validated = validator(
            [
                'month' => $request->query('month'),
                'year' => $request->query('year'),
            ],
            [
                'month' => [
                    'nullable',
                    'integer',
                    'between:1,12',
                ],

                'year' => [
                    'nullable',
                    'integer',
                    'between:2000,2100',
                ],
            ]
        )->validate();

        [$month, $year] = $this->period($validated);

        $user = $request->user();

        $ownerId = $user->isSuperAdmin()
            ? null
            : (int) $user->ownerId();

        $query = $this->visibleQuery($user);

        $this->loadPeriodData(
            $query,
            $ownerId,
            $month,
            $year
        );

        /*
         * Izravni URL prolazi istu tenant provjeru.
         */
        $record = $query->findOrFail($kpi);

        return response()->json([
            'data' =>
                (new KpiApiResource(
                    $record,
                    $month,
                    $year,
                    $ownerId
                ))->resolve($request),
        ]);
    }

    /**
     * Vidljive KPI definicije.
     *
     * Isto pravilo odabira kao u
     * KpiResource::getEloquentQuery().
     *
     * Organizacija vidi:
     * - vlastite KPI definicije
     * - globalne KPI definicije bez aktivne
     *   organizacijske zamjenske kopije
     *
     * Superadmin vidi sve neobrisane definicije.
     */
    private function visibleQuery(User $user): Builder
    {
        /*
         * SoftDeletes automatski isključuje
         * deaktivirane KPI definicije.
         */
        $query = Kpi::query();

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $ownerId = (int) $user->ownerId();

        if ($ownerId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(
            function (Builder $q) use ($ownerId): void {
                $q->where(
                    'kpis.user_id',
                    $ownerId
                )->orWhere(
                    function (Builder $global) use (
                        $ownerId
                    ): void {
                        $global
                            ->whereNull('kpis.user_id')
                            ->whereNotExists(
                                function (
                                    QueryBuilder $sub
                                ) use ($ownerId): void {
                                    $sub
                                        ->selectRaw('1')
                                        ->from(
                                            'kpis as org_kpis'
                                        )
                                        ->where(
                                            'org_kpis.user_id',
                                            $ownerId
                                        )
                                        ->whereNull(
                                            'org_kpis.deleted_at'
                                        )
                                        ->where(
                                            function (
                                                QueryBuilder $match
                                            ): void {
                                                $match
                                                    ->where(
                                                        function (
                                                            QueryBuilder $bySource
                                                        ): void {
                                                            $bySource
                                                                ->whereNotNull(
                                                                    'kpis.source_key'
                                                                )
                                                                ->whereColumn(
                                                                    'org_kpis.source_key',
                                                                    'kpis.source_key'
                                                                );
                                                        }
                                                    )
                                                    ->orWhere(
                                                        function (
                                                            QueryBuilder $byName
                                                        ): void {
                                                            $byName
                                                                ->whereNull(
                                                                    'kpis.source_key'
                                                                )
                                                                ->whereColumn(
                                                                    'org_kpis.name',
                                                                    'kpis.name'
                                                                );
                                                        }
                                                    );
                                            }
                                        );
                                }
                            );
                    }
                );
            }
        );
    }

    /**
     * Učitava samo podatke za odabranu organizaciju
     * i razdoblje.
     *
     * Superadmin nema odabranog ownera:
     * ne učitavamo ničije mjesečne vrijednosti.
     */
    private function loadPeriodData(
        Builder $query,
        ?int $ownerId,
        int $month,
        int $year
    ): void {
        if (
            $ownerId === null
            || $ownerId <= 0
        ) {
            return;
        }

        $query->with([
            'values' => function (
                $q
            ) use (
                $ownerId,
                $month,
                $year
            ): void {
                $q->where(
                    'user_id',
                    $ownerId
                )
                    ->where('month', $month)
                    ->where('year', $year);
            },

            'targetOverrides' => function (
                $q
            ) use (
                $ownerId,
                $month,
                $year
            ): void {
                $q->where(
                    'user_id',
                    $ownerId
                )
                    ->whereNotNull('month')
                    ->whereNotNull('year')
                    ->where(
                        function (
                            Builder $period
                        ) use (
                            $month,
                            $year
                        ): void {
                            $period
                                ->where(
                                    'year',
                                    '<',
                                    $year
                                )
                                ->orWhere(
                                    function (
                                        Builder $sameYear
                                    ) use (
                                        $month,
                                        $year
                                    ): void {
                                        $sameYear
                                            ->where(
                                                'year',
                                                $year
                                            )
                                            ->where(
                                                'month',
                                                '<=',
                                                $month
                                            );
                                    }
                                );
                        }
                    )
                    ->orderByDesc('year')
                    ->orderByDesc('month')
                    ->orderByDesc('id');
            },
        ]);
    }

    /**
     * Zadano razdoblje je tekući mjesec
     * prema vremenskoj zoni Europe/Zagreb.
     */
    private function period(array $validated): array
    {
        $now = Carbon::now('Europe/Zagreb');

        return [
            (int) (
                $validated['month'] ?? $now->month
            ),

            (int) (
                $validated['year'] ?? $now->year
            ),
        ];
    }
}
