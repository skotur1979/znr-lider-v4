<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ObservationIndexRequest;
use App\Http\Resources\Api\V1\ObservationApiResource;
use App\Models\Observation;
use App\Support\Api\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ObservationController extends Controller
{
    public function index(
        ObservationIndexRequest $request
    ): JsonResponse {
        $validated = $request->validated();

        $query = TenantScope::apply(
            Observation::query(),
            $request->user()
        );

        /*
         * Pretraga poslovnih podataka.
         * Uvijek unutar tenant scopea.
         */
        $search = trim(
            (string) ($validated['search'] ?? '')
        );

        if ($search !== '') {
            $query->where(
                function (Builder $query) use ($search): void {
                    $query
                        ->where(
                            'item',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'location',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'action',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'responsible',
                            'like',
                            '%' . $search . '%'
                        );
                }
            );
        }

        /*
         * Dopušteni filteri.
         */
        foreach ([
            'status',
            'observation_type',
            'priority',
        ] as $field) {
            if (filled($validated[$field] ?? null)) {
                $query->where(
                    $field,
                    $validated[$field]
                );
            }
        }

        /*
         * Raspon datuma događaja.
         */
        if (filled($validated['date_from'] ?? null)) {
            $query->whereDate(
                'incident_date',
                '>=',
                $validated['date_from']
            );
        }

        if (filled($validated['date_to'] ?? null)) {
            $query->whereDate(
                'incident_date',
                '<=',
                $validated['date_to']
            );
        }

        /*
         * Sortiranje i paginacija.
         */
        $sort = $validated['sort']
            ?? 'incident_date';

        $direction = $validated['direction']
            ?? 'desc';

        $perPage = (int) (
            $validated['per_page'] ?? 25
        );

        $observations = $query
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' =>
                ObservationApiResource::collection(
                    $observations->items()
                )->resolve($request),

            'meta' => [
                'current_page' =>
                    $observations->currentPage(),

                'per_page' =>
                    $observations->perPage(),

                'total' =>
                    $observations->total(),

                'last_page' =>
                    $observations->lastPage(),
            ],
        ]);
    }

    public function show(
        Request $request,
        int $observation
    ): JsonResponse {
        $record = TenantScope::apply(
            Observation::query(),
            $request->user()
        )->findOrFail($observation);

        return response()->json([
            'data' =>
                ObservationApiResource::make(
                    $record
                )->resolve($request),
        ]);
    }
}
