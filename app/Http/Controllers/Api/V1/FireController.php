<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\FireIndexRequest;
use App\Http\Resources\Api\V1\FireApiResource;
use App\Models\Fire;
use App\Support\Api\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FireController extends Controller
{
    public function index(
        FireIndexRequest $request
    ): JsonResponse {
        $validated = $request->validated();

        $query = TenantScope::apply(
            Fire::query(),
            $request->user()
        );

        /*
         * Pretraga unutar vlastite organizacije.
         */
        $search = trim(
            (string) ($validated['search'] ?? '')
        );

        if ($search !== '') {
            $query->where(
                function (Builder $query) use ($search): void {
                    $query
                        ->where(
                            'place',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'type',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'factory_number_year_of_production',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'serial_label_number',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'service',
                            'like',
                            '%' . $search . '%'
                        );
                }
            );
        }

        /*
         * Filter prema vrsti aparata.
         */
        if (filled($validated['type'] ?? null)) {
            $query->where(
                'type',
                $validated['type']
            );
        }

        /*
         * Filter prema roku periodičkog servisa.
         */
        if (filled($validated['service_due_from'] ?? null)) {
            $query->whereDate(
                'examination_valid_until',
                '>=',
                $validated['service_due_from']
            );
        }

        if (filled($validated['service_due_to'] ?? null)) {
            $query->whereDate(
                'examination_valid_until',
                '<=',
                $validated['service_due_to']
            );
        }

        /*
         * Sortiranje i paginacija.
         */
        $sort = $validated['sort']
            ?? 'examination_valid_until';

        $direction = $validated['direction']
            ?? 'asc';

        $perPage = (int) (
            $validated['per_page'] ?? 25
        );

        $fires = $query
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' =>
                FireApiResource::collection(
                    $fires->items()
                )->resolve($request),

            'meta' => [
                'current_page' =>
                    $fires->currentPage(),

                'per_page' =>
                    $fires->perPage(),

                'total' =>
                    $fires->total(),

                'last_page' =>
                    $fires->lastPage(),
            ],
        ]);
    }

    public function show(
        Request $request,
        int $fire
    ): JsonResponse {
        $record = TenantScope::apply(
            Fire::query(),
            $request->user()
        )->findOrFail($fire);

        return response()->json([
            'data' =>
                FireApiResource::make(
                    $record
                )->resolve($request),
        ]);
    }
}
