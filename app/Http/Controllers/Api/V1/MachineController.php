<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MachineIndexRequest;
use App\Http\Resources\Api\V1\MachineApiResource;
use App\Models\Machine;
use App\Support\Api\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MachineController extends Controller
{
    public function index(
        MachineIndexRequest $request
    ): JsonResponse {
        $validated = $request->validated();

        $query = TenantScope::apply(
            Machine::query(),
            $request->user()
        );

        $search = trim(
            (string) ($validated['search'] ?? '')
        );

        if ($search !== '') {
            $query->where(
                function (Builder $query) use ($search): void {
                    $query
                        ->where(
                            'name',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'manufacturer',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'factory_number',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'inventory_number',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'location',
                            'like',
                            '%' . $search . '%'
                        );
                }
            );
        }

        $sort = $validated['sort']
            ?? 'examination_valid_until';

        $direction = $validated['direction']
            ?? 'asc';

        $perPage = (int) (
            $validated['per_page'] ?? 25
        );

        $machines = $query
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' =>
                MachineApiResource::collection(
                    $machines->items()
                )->resolve($request),

            'meta' => [
                'current_page' =>
                    $machines->currentPage(),

                'per_page' =>
                    $machines->perPage(),

                'total' =>
                    $machines->total(),

                'last_page' =>
                    $machines->lastPage(),
            ],
        ]);
    }

    public function show(
        Request $request,
        int $machine
    ): JsonResponse {
        $record = TenantScope::apply(
            Machine::query(),
            $request->user()
        )->findOrFail($machine);

        return response()->json([
            'data' =>
                MachineApiResource::make(
                    $record
                )->resolve($request),
        ]);
    }
}
